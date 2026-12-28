<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Comment;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Folder;
use App\Models\FolderPermission;
use App\Models\Notification;
use App\Models\User;
use App\Services\FolderPermissionService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminUsersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function createUserWithRole(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->syncRoles([$role]);

        return $user;
    }

    public function test_non_administrators_cannot_access_admin_users_module(): void
    {
        $jefatura = $this->createUserWithRole('Jefatura');
        $colaborador = $this->createUserWithRole('Colaborador');
        $target = $this->createUserWithRole('Colaborador');

        foreach ([$jefatura, $colaborador] as $user) {
            $this->actingAs($user)->get(route('admin.users.index'))->assertForbidden();
            $this->actingAs($user)->get(route('admin.users.create'))->assertForbidden();
            $this->actingAs($user)->post(route('admin.users.store'), [
                'name' => 'Intento',
                'email' => 'intento@sdr.local',
                'password' => 'Sdr2026!',
                'password_confirmation' => 'Sdr2026!',
                'role' => 'Colaborador',
            ])->assertForbidden();
            $this->actingAs($user)->get(route('admin.users.edit', $target))->assertForbidden();
            $this->actingAs($user)->patch(route('admin.users.update', $target), [
                'name' => 'Intento Edit',
                'email' => 'intento-edit@sdr.local',
            ])->assertForbidden();
            $this->actingAs($user)->patch(route('admin.users.update-role', $target), [
                'role' => 'Jefatura',
            ])->assertForbidden();
            $this->actingAs($user)->patch(route('admin.users.toggle-status', $target))->assertForbidden();
            $this->actingAs($user)->delete(route('admin.users.destroy', $target))->assertForbidden();
        }
    }

    public function test_sidebar_shows_users_link_only_to_administrators(): void
    {
        $admin = $this->createUserWithRole('Administrador');
        $colaborador = $this->createUserWithRole('Colaborador');

        $this->actingAs($admin)
            ->get(route('home'))
            ->assertOk()
            ->assertSee('Usuarios y roles')
            ->assertSee(route('admin.users.index'));

        $this->actingAs($colaborador)
            ->get(route('home'))
            ->assertOk()
            ->assertDontSee('Usuarios y roles')
            ->assertDontSee(route('admin.users.index'));
    }

    public function test_administrator_can_list_and_filter_users(): void
    {
        $admin = $this->createUserWithRole('Administrador', ['name' => 'Admin Principal']);
        $this->createUserWithRole('Jefatura', ['name' => 'Carla Jefa', 'email' => 'carla@sdr.local']);
        $this->createUserWithRole('Colaborador', ['name' => 'Pedro Inactivo', 'email' => 'pedro@sdr.local', 'is_active' => false]);

        $this->actingAs($admin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee('Admin Principal')
            ->assertSee('Carla Jefa')
            ->assertSee('Pedro Inactivo');

        $this->actingAs($admin)
            ->get(route('admin.users.index', ['role' => 'Jefatura']))
            ->assertOk()
            ->assertSee('Carla Jefa')
            ->assertDontSee('Pedro Inactivo');

        $this->actingAs($admin)
            ->get(route('admin.users.index', ['status' => 'inactive']))
            ->assertOk()
            ->assertSee('Pedro Inactivo')
            ->assertDontSee('Carla Jefa');
    }

    public function test_administrator_can_create_user_with_role(): void
    {
        $admin = $this->createUserWithRole('Administrador');

        $response = $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Lucía Pérez',
            'email' => 'LUCIA@SDR.LOCAL',
            'password' => 'ClaveSegura2026!',
            'password_confirmation' => 'ClaveSegura2026!',
            'role' => 'Jefatura',
            'is_active' => '1',
        ]);

        $response->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('status');

        $created = User::where('email', 'lucia@sdr.local')->first();
        $this->assertNotNull($created);
        $this->assertTrue($created->is_active);
        $this->assertTrue($created->hasRole('Jefatura'));
    }

    public function test_administrator_can_change_role_and_toggle_status_of_other_users(): void
    {
        $admin = $this->createUserWithRole('Administrador');
        $target = $this->createUserWithRole('Colaborador', ['is_active' => true]);

        $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->patch(route('admin.users.update-role', $target), [
                'role' => 'Jefatura',
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('status');

        $target->refresh();
        $this->assertTrue($target->hasRole('Jefatura'));
        $this->assertFalse($target->hasRole('Colaborador'));

        $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->patch(route('admin.users.toggle-status', $target))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('status');

        $this->assertFalse($target->fresh()->is_active);

        $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->patch(route('admin.users.toggle-status', $target))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('status');

        $this->assertTrue($target->fresh()->is_active);
    }

    public function test_administrator_cannot_deactivate_self_or_remove_own_admin_role(): void
    {
        $admin = $this->createUserWithRole('Administrador', ['is_active' => true]);

        $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->patch(route('admin.users.toggle-status', $admin))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('error');

        $this->assertTrue($admin->fresh()->is_active);

        $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->patch(route('admin.users.update-role', $admin), [
                'role' => 'Colaborador',
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('error');

        $this->assertTrue($admin->fresh()->hasRole('Administrador'));
    }

    public function test_administrator_can_edit_user_name_email_and_optional_password_with_audit_and_remember_token_rotation(): void
    {
        $admin = $this->createUserWithRole('Administrador');
        $other = $this->createUserWithRole('Colaborador', ['email' => 'existente@sdr.local']);
        $target = $this->createUserWithRole('Colaborador', [
            'name' => 'Nombre Original',
            'email' => 'original@sdr.local',
            'password' => Hash::make('ClaveOriginal2026!'),
            'remember_token' => 'token-inicial-12345',
        ]);

        // Vista de edición accesible solo para Administrador.
        $this->actingAs($admin)
            ->get(route('admin.users.edit', $target))
            ->assertOk()
            ->assertSee('Nombre Original')
            ->assertSee('original@sdr.local');

        // Rechaza correo electrónico duplicado perteneciente a otro usuario.
        $this->actingAs($admin)
            ->from(route('admin.users.edit', $target))
            ->patch(route('admin.users.update', $target), [
                'name' => 'Nombre Intento',
                'email' => 'EXISTENTE@SDR.LOCAL',
            ])
            ->assertRedirect(route('admin.users.edit', $target))
            ->assertSessionHasErrors('email');

        $this->assertSame('original@sdr.local', $target->fresh()->email);

        // Actualiza nombre y correo manteniendo contraseña actual cuando password viene vacío.
        $this->actingAs($admin)
            ->patch(route('admin.users.update', $target), [
                'name' => 'Nombre Actualizado',
                'email' => 'ACTUALIZADO@SDR.LOCAL',
                'password' => '',
                'password_confirmation' => '',
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('status');

        $target->refresh();
        $this->assertSame('Nombre Actualizado', $target->name);
        $this->assertSame('actualizado@sdr.local', $target->email);
        $this->assertTrue(Hash::check('ClaveOriginal2026!', $target->password));
        $this->assertNotSame('token-inicial-12345', $target->remember_token);
        $tokenAfterEmailChange = $target->remember_token;

        $logEmail = AuditLog::where('action', 'user.updated')
            ->where('target_id', $target->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($logEmail);
        $this->assertSame(['name', 'email'], $logEmail->metadata['changed_fields']);
        $this->assertSame('Nombre Original', $logEmail->metadata['previous_name']);
        $this->assertSame('Nombre Actualizado', $logEmail->metadata['new_name']);
        $this->assertSame('original@sdr.local', $logEmail->metadata['previous_email']);
        $this->assertSame('actualizado@sdr.local', $logEmail->metadata['new_email']);

        // También permite mantener el mismo correo (Rule::unique ignore) y cambiar solo la contraseña.
        $this->actingAs($admin)
            ->patch(route('admin.users.update', $target), [
                'name' => 'Nombre Actualizado',
                'email' => 'actualizado@sdr.local',
                'password' => 'NuevaClave2026!',
                'password_confirmation' => 'NuevaClave2026!',
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('status');

        $target->refresh();
        $this->assertTrue(Hash::check('NuevaClave2026!', $target->password));
        $this->assertNotSame($tokenAfterEmailChange, $target->remember_token);

        $logPassword = AuditLog::where('action', 'user.updated')
            ->where('target_id', $target->id)
            ->latest('id')
            ->first();

        $this->assertSame(['password'], $logPassword->metadata['changed_fields']);
        $this->assertTrue($logPassword->metadata['password_updated']);
    }

    public function test_protected_admin_accounts_cannot_be_deleted_and_view_hides_delete_button(): void
    {
        $masterAdmin = $this->createUserWithRole('Administrador', [
            'name' => 'Administrador SDR',
            'email' => 'admin@sdr.local',
        ]);
        $secondAdmin = $this->createUserWithRole('Administrador', [
            'name' => 'Segundo Admin',
            'email' => 'admin2@sdr.local',
        ]);
        $colaborador = $this->createUserWithRole('Colaborador', [
            'name' => 'Colaborador Eliminable',
            'email' => 'eliminable@sdr.local',
        ]);

        // Cuenta maestra admin@sdr.local (y/o ID 1) protegida con 403.
        $this->actingAs($secondAdmin)
            ->delete(route('admin.users.destroy', $masterAdmin))
            ->assertForbidden();

        // Sesión activa propia protegida con 403.
        $this->actingAs($secondAdmin)
            ->delete(route('admin.users.destroy', $secondAdmin))
            ->assertForbidden();

        // En la vista no aparece acción DELETE para cuenta maestra ni sesión propia, pero sí para cuentas no protegidas.
        $this->actingAs($secondAdmin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertDontSee('action="'.route('admin.users.destroy', $masterAdmin).'"', false)
            ->assertDontSee('action="'.route('admin.users.destroy', $secondAdmin).'"', false)
            ->assertSee('action="'.route('admin.users.destroy', $colaborador).'"', false);

        // Si el administrador maestro está inactivo y solo queda 1 Administrador activo,
        // incluso al consultar protección del último administrador activo se mantiene intacto.
        $masterAdmin->forceFill(['is_active' => false])->save();
        $this->actingAs($secondAdmin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertDontSee('action="'.route('admin.users.destroy', $secondAdmin).'"', false);
    }

    public function test_master_admin_cannot_be_modified_demoted_or_disabled_by_another_administrator(): void
    {
        // Ocupar el ID 1 para que el segundo administrador no sea tratado como cuenta maestra.
        $this->createUserWithRole('Colaborador', ['email' => 'reserva@sdr.local']);

        $secondAdmin = $this->createUserWithRole('Administrador', [
            'name' => 'Segundo Admin',
            'email' => 'admin2@sdr.local',
        ]);
        $masterAdmin = $this->createUserWithRole('Administrador', [
            'name' => 'Administrador SDR',
            'email' => 'admin@sdr.local',
            'password' => Hash::make('ClaveMaestra2026!'),
            'is_active' => true,
        ]);

        $this->actingAs($secondAdmin)
            ->from(route('admin.users.index'))
            ->patch(route('admin.users.update', $masterAdmin), [
                'name' => 'Cuenta Secuestrada',
                'email' => 'secuestrada@sdr.local',
                'password' => 'Hackeada2026!',
                'password_confirmation' => 'Hackeada2026!',
            ])
            ->assertForbidden();

        $this->actingAs($secondAdmin)
            ->from(route('admin.users.index'))
            ->patch(route('admin.users.update-role', $masterAdmin), [
                'role' => 'Colaborador',
            ])
            ->assertForbidden();

        $this->actingAs($secondAdmin)
            ->from(route('admin.users.index'))
            ->patch(route('admin.users.toggle-status', $masterAdmin))
            ->assertForbidden();

        $masterAdmin->refresh();
        $this->assertSame('Administrador SDR', $masterAdmin->name);
        $this->assertSame('admin@sdr.local', $masterAdmin->email);
        $this->assertTrue($masterAdmin->hasRole('Administrador'));
        $this->assertTrue($masterAdmin->is_active);
        $this->assertTrue(Hash::check('ClaveMaestra2026!', $masterAdmin->password));
    }

    public function test_administrator_can_soft_delete_user_preserving_history_releasing_email_and_revoking_access(): void
    {
        $admin = $this->createUserWithRole('Administrador', [
            'name' => 'Administrador SDR',
            'email' => 'admin@sdr.local',
        ]);
        $target = $this->createUserWithRole('Colaborador', [
            'name' => 'Carlos Colaborador',
            'email' => 'carlos@sdr.local',
            'password' => Hash::make('Sdr2026!'),
        ]);
        $inactiveAuthor = $this->createUserWithRole('Colaborador', [
            'name' => 'Lucía Inactiva',
            'email' => 'lucia.inactiva@sdr.local',
            'is_active' => false,
        ]);

        $folder = Folder::create([
            'name' => 'Proyectos SGI',
            'created_by' => $target->id,
        ]);
        app(FolderPermissionService::class)->grantAccess($folder, $target, $admin);
        app(FolderPermissionService::class)->grantAccess($folder, 'Colaborador', $admin);

        $document = Document::create([
            'folder_id' => $folder->id,
            'name' => 'Contrato Vigente 2026.pdf',
            'extension' => 'pdf',
            'status' => Document::STATUS_ACTIVE,
            'created_by' => $target->id,
        ]);
        $version = DocumentVersion::create([
            'document_id' => $document->id,
            'version_number' => 1,
            'storage_key' => 'documents/test-contrato.pdf',
            'storage_disk' => 'local',
            'original_name' => 'Contrato Vigente 2026.pdf',
            'mime_type' => 'application/pdf',
            'size' => 2048,
            'sha256' => str_repeat('a', 64),
            'uploaded_by' => $target->id,
            'is_active' => true,
        ]);
        $document->forceFill(['current_version_id' => $version->id])->save();

        $inactiveDocument = Document::create([
            'folder_id' => $folder->id,
            'name' => 'Minuta Antigua.pdf',
            'extension' => 'pdf',
            'status' => Document::STATUS_ACTIVE,
            'created_by' => $inactiveAuthor->id,
        ]);

        $comment = Comment::create([
            'document_id' => $document->id,
            'user_id' => $target->id,
            'body' => 'Comentario histórico conservado',
        ]);

        Notification::create([
            'user_id' => $target->id,
            'type' => 'comment.created',
            'title' => 'Aviso',
            'body' => 'Mensaje',
            'data' => [],
        ]);

        DB::table('password_reset_tokens')->insert([
            'email' => 'carlos@sdr.local',
            'token' => Hash::make('reset-token'),
            'created_at' => now(),
        ]);

        DB::table('sessions')->insert([
            'id' => 'session-carlos-active',
            'user_id' => $target->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => base64_encode('test'),
            'last_activity' => now()->timestamp,
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.users.destroy', $target))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('status');

        $this->assertSoftDeleted('users', ['id' => $target->id]);

        $trashedTarget = User::withTrashed()->findOrFail($target->id);
        $this->assertStringStartsWith('deleted_', $trashedTarget->email);
        $this->assertNotSame('carlos@sdr.local', $trashedTarget->email);
        $this->assertFalse($trashedTarget->is_active);

        // Limpieza de permisos directos, notificaciones, tokens y sesiones.
        $this->assertSame(0, FolderPermission::query()->forUser($target->id)->count());
        $this->assertSame(0, Notification::query()->where('user_id', $target->id)->count());
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'carlos@sdr.local']);
        $this->assertDatabaseMissing('sessions', ['user_id' => $target->id]);

        // Auditoría registrada con actor_name y actor_email.
        $deleteLog = AuditLog::where('action', 'user.deleted')
            ->where('target_id', $target->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($deleteLog);
        $this->assertSame('Administrador SDR', $deleteLog->actor_name);
        $this->assertSame('admin@sdr.local', $deleteLog->actor_email);
        $this->assertSame('Carlos Colaborador', $deleteLog->target_label);
        $this->assertSame('carlos@sdr.local', $deleteLog->metadata['deleted_user_email']);

        // Conservación de carpetas, documentos, versiones y comentarios.
        $this->assertDatabaseHas('folders', ['id' => $folder->id, 'created_by' => $target->id]);
        $this->assertDatabaseHas('documents', ['id' => $document->id, 'created_by' => $target->id]);
        $this->assertDatabaseHas('document_versions', ['id' => $version->id, 'uploaded_by' => $target->id]);
        $this->assertDatabaseHas('comments', ['id' => $comment->id, 'user_id' => $target->id]);

        // Listado y contador excluyen al usuario eliminado (primero consume flash de confirmación, luego verifica tabla limpia).
        $this->actingAs($admin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee('Usuario Carlos Colaborador eliminado correctamente')
            ->assertDontSee('carlos@sdr.local')
            ->assertSee('2 usuarios');

        $this->actingAs($admin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertDontSee('Carlos Colaborador')
            ->assertSee('2 usuarios');

        // Relaciones históricas con withTrashed() muestran etiquetas visuales sin errores null.
        $this->actingAs($admin)
            ->get(route('folders.show', $folder))
            ->assertOk()
            ->assertSee('Carlos Colaborador')
            ->assertSee('(Usuario eliminado)')
            ->assertSee('Lucía Inactiva')
            ->assertSee('(Inactivo)');

        $this->actingAs($admin)
            ->get(route('documents.show', $document))
            ->assertOk()
            ->assertSee('Carlos Colaborador')
            ->assertSee('(Usuario eliminado)')
            ->assertSee('Comentario histórico conservado');

        $this->actingAs($admin)
            ->get(route('documents.search', ['q' => 'Contrato']))
            ->assertOk()
            ->assertSee('Carlos Colaborador')
            ->assertSee('(Usuario eliminado)');

        // Bloqueo de acceso tras baja o desactivación (cerrando sesión admin para probar /login como invitado).
        $this->post('/logout');
        $this->assertGuest();

        $this->from('/login')
            ->post('/login', [
                'email' => 'carlos@sdr.local',
                'password' => 'Sdr2026!',
            ])
            ->assertRedirect('/login');
        $this->assertGuest();

        $this->actingAs($trashedTarget)
            ->get(route('home'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        // Reutilización inmediata del correo original liberado.
        $this->actingAs($admin)
            ->post(route('admin.users.store'), [
                'name' => 'Nuevo Carlos',
                'email' => 'carlos@sdr.local',
                'password' => 'NuevaClave2026!',
                'password_confirmation' => 'NuevaClave2026!',
                'role' => 'Colaborador',
                'is_active' => '1',
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('status');

        $recreated = User::where('email', 'carlos@sdr.local')->first();
        $this->assertNotNull($recreated);
        $this->assertNotSame($target->id, $recreated->id);

        $this->post('/logout');
        $this->post('/login', [
            'email' => 'carlos@sdr.local',
            'password' => 'NuevaClave2026!',
        ])->assertRedirect('/');
        $this->assertAuthenticatedAs($recreated);

        $this->assertNotNull($inactiveDocument->id);
    }
}
