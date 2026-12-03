<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Comment;
use App\Models\Document;
use App\Models\Folder;
use App\Models\Notification;
use App\Models\User;
use App\Services\FolderPermissionService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\TestCase;

class AuditTrashCommentsNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private FolderPermissionService $permissions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->permissions = app(FolderPermissionService::class);
    }

    private function createUserWithRole(string $role, array $attributes = []): User
    {
        $user = User::factory()->create(array_merge(['is_active' => true], $attributes));
        $user->syncRoles([$role]);

        return $user;
    }

    public function test_audit_log_model_is_immutable_and_records_key_events(): void
    {
        Storage::fake('local');

        $admin = $this->createUserWithRole('Administrador', [
            'email' => 'admin-audit@sdr.local',
            'password' => Hash::make('Sdr2026!'),
        ]);

        // Login fallido registra actor_email snapshot y login_failed.
        $this->post('/login', [
            'email' => 'admin-audit@sdr.local',
            'password' => 'WrongPass!',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'login_failed',
            'actor_email' => 'admin-audit@sdr.local',
        ]);

        // Login exitoso registra login.
        $this->post('/login', [
            'email' => 'admin-audit@sdr.local',
            'password' => 'Sdr2026!',
        ])->assertRedirect('/');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'login',
            'actor_id' => $admin->id,
            'actor_email' => 'admin-audit@sdr.local',
        ]);

        // Subida, vista previa, descarga y eliminación de documento.
        $folder = Folder::create(['name' => 'Legal']);
        $uploadResponse = $this->actingAs($admin)->postJson(route('documents.store', $folder), [
            'file' => UploadedFile::fake()->create('Contrato.pdf', 25, 'application/pdf'),
        ])->assertCreated();

        $doc = Document::findOrFail($uploadResponse->json('id'));

        $this->actingAs($admin)->get(route('documents.preview', $doc))->assertOk();
        $this->actingAs($admin)->get(route('documents.download', $doc))->assertOk();
        $this->actingAs($admin)->delete(route('documents.destroy', $doc))->assertRedirect();

        foreach (['document.uploaded', 'document.viewed', 'document.downloaded', 'document.deleted'] as $expectedAction) {
            $this->assertDatabaseHas('audit_logs', [
                'action' => $expectedAction,
                'target_id' => $doc->id,
                'actor_id' => $admin->id,
            ]);
        }

        // Vista de auditoría exclusiva para Administrador.
        $colaborador = $this->createUserWithRole('Colaborador');
        $this->actingAs($colaborador)->get(route('admin.audit-logs.index'))->assertForbidden();
        $this->actingAs($admin)
            ->get(route('admin.audit-logs.index', ['action' => 'document.uploaded']))
            ->assertOk()
            ->assertSee('document.uploaded')
            ->assertSee('Documento subido')
            ->assertSee('Contrato.pdf');

        // Inmutabilidad: update y delete lanzan LogicException.
        $log = AuditLog::firstOrFail();

        $this->expectException(LogicException::class);
        $log->update(['action' => 'tampered']);
    }

    public function test_audit_log_delete_throws_logic_exception(): void
    {
        $admin = $this->createUserWithRole('Administrador');
        $this->actingAs($admin)->patch(route('profile.update'), ['name' => 'Nuevo Nombre']);

        $log = AuditLog::where('action', 'profile.updated')->firstOrFail();

        $this->expectException(LogicException::class);
        $log->delete();
    }

    public function test_audit_logs_display_spanish_business_labels_grouped_filter_and_readable_csv_without_mutating_db(): void
    {
        $admin = $this->createUserWithRole('Administrador', [
            'name' => 'Admin Auditor',
            'email' => 'auditor@sdr.local',
        ]);

        $viewedLog = AuditLog::create([
            'actor_id' => $admin->id,
            'actor_name' => $admin->name,
            'actor_email' => $admin->email,
            'action' => 'document.viewed',
            'target_type' => Document::class,
            'target_id' => 501,
            'target_label' => 'Manual Operativo.pdf',
            'ip_address' => '127.0.0.1',
            'created_at' => now()->subMinutes(10),
        ]);

        $failedLog = AuditLog::create([
            'actor_id' => null,
            'actor_name' => null,
            'actor_email' => 'intruso@sdr.local',
            'action' => 'login_failed',
            'target_label' => 'intruso@sdr.local',
            'ip_address' => '127.0.0.2',
            'created_at' => now()->subMinutes(8),
        ]);

        $deletedUserLog = AuditLog::create([
            'actor_id' => $admin->id,
            'actor_name' => $admin->name,
            'actor_email' => $admin->email,
            'action' => 'user.deleted',
            'target_type' => User::class,
            'target_id' => 999,
            'target_label' => 'Ex Colaborador',
            'ip_address' => '127.0.0.1',
            'created_at' => now()->subMinutes(5),
        ]);

        $customLog = AuditLog::create([
            'actor_id' => $admin->id,
            'actor_name' => $admin->name,
            'actor_email' => $admin->email,
            'action' => 'custom.system_check',
            'target_label' => 'Sistema',
            'ip_address' => '127.0.0.1',
            'created_at' => now()->subMinute(),
        ]);

        // Vista general: muestra etiquetas empresariales en español, tooltips técnicos, colores semánticos y select agrupado.
        $indexResponse = $this->actingAs($admin)
            ->get(route('admin.audit-logs.index'))
            ->assertOk();

        $indexResponse->assertSee('<span class="ta-badge ta-badge-info" title="document.viewed">', false)
            ->assertSee('Documento visualizado')
            ->assertSee('<span class="ta-badge ta-badge-danger" title="login_failed">', false)
            ->assertSee('Intento de acceso fallido')
            ->assertSee('<span class="ta-badge ta-badge-danger" title="user.deleted">', false)
            ->assertSee('Usuario eliminado')
            ->assertSee('<span class="ta-badge ta-badge-neutral" title="custom.system_check">', false)
            ->assertSee('Custom system check')
            ->assertSee('<optgroup label="Documentos">', false)
            ->assertSee('<option value="document.viewed"', false);

        // Filtrado SQL exacto por código técnico manteniendo etiquetas legibles.
        $this->actingAs($admin)
            ->get(route('admin.audit-logs.index', ['action' => 'document.viewed']))
            ->assertOk()
            ->assertSee('Manual Operativo.pdf')
            ->assertSee('Documento visualizado')
            ->assertDontSee('Ex Colaborador');

        // Exportación CSV incluye descripción legible en español y código técnico en columna aparte.
        $csvResponse = $this->actingAs($admin)
            ->get(route('audit-logs.export', ['action' => 'document.viewed']))
            ->assertOk();

        $csv = $csvResponse->streamedContent();
        $this->assertStringContainsString('Acción;"Código Técnico"', $csv);
        $this->assertStringContainsString('"Documento visualizado";document.viewed', $csv);
        $this->assertStringContainsString('Manual Operativo.pdf', $csv);
        $this->assertStringNotContainsString('user.deleted', $csv);

        // Los registros originales en BD permanecen intactos e inmutables.
        $this->assertSame('document.viewed', $viewedLog->fresh()->action);
        $this->assertSame('login_failed', $failedLog->fresh()->action);
        $this->assertSame('user.deleted', $deletedUserLog->fresh()->action);
        $this->assertSame('custom.system_check', $customLog->fresh()->action);
    }

    public function test_trash_restoration_is_exclusive_to_administrator_and_notifies_creator(): void
    {
        Storage::fake('local');

        $admin = $this->createUserWithRole('Administrador');
        $jefatura = $this->createUserWithRole('Jefatura');
        $colaborador = $this->createUserWithRole('Colaborador');

        $folder = Folder::create(['name' => 'Finanzas']);
        $this->permissions->grantAccess($folder, 'Jefatura');
        $this->permissions->grantAccess($folder, 'Colaborador');

        $upload = $this->actingAs($colaborador)->postJson(route('documents.store', $folder), [
            'file' => UploadedFile::fake()->create('Factura.pdf', 10, 'application/pdf'),
        ])->assertCreated();

        $doc = Document::findOrFail($upload->json('id'));

        $this->actingAs($colaborador)->delete(route('documents.destroy', $doc))->assertRedirect();
        $this->assertSame(Document::STATUS_TRASHED, $doc->fresh()->status);

        // No administradores no pueden ver ni restaurar la papelera.
        $this->actingAs($jefatura)->get(route('admin.trash.index'))->assertForbidden();
        $this->actingAs($jefatura)->post(route('admin.trash.restore', $doc))->assertForbidden();
        $this->actingAs($colaborador)->post(route('admin.trash.restore', $doc))->assertForbidden();

        // Administrador puede listar y restaurar.
        $this->actingAs($admin)
            ->get(route('admin.trash.index'))
            ->assertOk()
            ->assertSee('Factura.pdf');

        $this->actingAs($admin)
            ->post(route('admin.trash.restore', $doc))
            ->assertRedirect(route('admin.trash.index'))
            ->assertSessionHas('status');

        $restored = $doc->fresh();
        $this->assertSame(Document::STATUS_ACTIVE, $restored->status);
        $this->assertNull($restored->deleted_at);
        $this->assertNull($restored->deleted_by);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'document.restored',
            'target_id' => $doc->id,
        ]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $colaborador->id,
            'type' => 'document.restored',
        ]);
    }

    public function test_purge_trash_command_deletes_binaries_after_60_days_and_preserves_document_and_audit(): void
    {
        Storage::fake('local');

        $admin = $this->createUserWithRole('Administrador');
        $folder = Folder::create(['name' => 'Archivo']);

        // Subir y reemplazar para tener 2 versiones físicas del documento.
        $upload = $this->actingAs($admin)->postJson(route('documents.store', $folder), [
            'file' => UploadedFile::fake()->createWithContent('Antiguo.pdf', 'v1'),
        ])->assertCreated();

        $this->actingAs($admin)->postJson(route('documents.store', $folder), [
            'file' => UploadedFile::fake()->createWithContent('Antiguo.pdf', 'v2'),
            'conflict_strategy' => 'replace',
        ])->assertCreated();

        $expiredDoc = Document::findOrFail($upload->json('id'));
        $expiredKeys = $expiredDoc->versions->pluck('storage_key')->all();

        $recentUpload = $this->actingAs($admin)->postJson(route('documents.store', $folder), [
            'file' => UploadedFile::fake()->createWithContent('Reciente.pdf', 'recent'),
        ])->assertCreated();
        $recentDoc = Document::findOrFail($recentUpload->json('id'));
        $recentKey = $recentDoc->currentVersion->storage_key;

        $expiredDoc->forceFill([
            'status' => Document::STATUS_TRASHED,
            'deleted_at' => now()->subDays(61),
            'deleted_by' => $admin->id,
        ])->save();

        $recentDoc->forceFill([
            'status' => Document::STATUS_TRASHED,
            'deleted_at' => now()->subDays(15),
            'deleted_by' => $admin->id,
        ])->save();

        $this->artisan('documents:purge-trash')->assertSuccessful();

        // Binarios del documento > 60 días eliminados; fila en documents preservada como purged.
        foreach ($expiredKeys as $key) {
            Storage::disk('local')->assertMissing($key);
        }

        $this->assertDatabaseHas('documents', [
            'id' => $expiredDoc->id,
            'status' => Document::STATUS_PURGED,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'document.purged',
            'target_id' => $expiredDoc->id,
        ]);

        // Documento reciente (15 días) sigue en trashed con su binario intacto.
        Storage::disk('local')->assertExists($recentKey);
        $this->assertSame(Document::STATUS_TRASHED, $recentDoc->fresh()->status);
    }

    public function test_comments_enforce_document_access_and_create_notifications(): void
    {
        Storage::fake('local');

        $admin = $this->createUserWithRole('Administrador');
        $author = $this->createUserWithRole('Jefatura');
        $colleague = $this->createUserWithRole('Colaborador');
        $outsider = $this->createUserWithRole('Colaborador');

        $folder = Folder::create(['name' => 'Proyectos']);
        $this->permissions->grantAccess($folder, $author);
        $this->permissions->grantAccess($folder, $colleague);

        $upload = $this->actingAs($author)->postJson(route('documents.store', $folder), [
            'file' => UploadedFile::fake()->create('Plan.pdf', 15, 'application/pdf'),
        ])->assertCreated();

        $doc = Document::findOrFail($upload->json('id'));

        // Usuario sin acceso a carpeta no puede ver ni comentar.
        $this->actingAs($outsider)->get(route('documents.show', $doc))->assertForbidden();
        $this->actingAs($outsider)->post(route('comments.store', $doc), [
            'body' => 'Intento sin acceso',
        ])->assertForbidden();

        // Colega con acceso puede comentar y notifica al autor del documento.
        $this->actingAs($colleague)
            ->post(route('comments.store', $doc), ['body' => 'Revisado y aprobado'])
            ->assertRedirect(route('documents.show', $doc));

        $comment = Comment::where('document_id', $doc->id)->firstOrFail();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'comment.created',
            'target_id' => $comment->id,
        ]);

        // Verificar polling de unread-count para el autor del documento.
        $this->actingAs($author)
            ->getJson(route('notifications.unread-count'))
            ->assertOk()
            ->assertJson(['unread_count' => 1]);

        $this->actingAs($author)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('Nuevo comentario en tu documento');

        $this->actingAs($author)
            ->postJson(route('notifications.mark-read'))
            ->assertOk()
            ->assertJson(['unread_count' => 0]);

        // Un tercero (incluso Jefatura) no puede borrar comentario ajeno; autor y Admin sí.
        $this->actingAs($author)->delete(route('comments.destroy', $comment))->assertForbidden();
        $this->actingAs($admin)->delete(route('comments.destroy', $comment))->assertRedirect();

        $this->assertDatabaseMissing('comments', ['id' => $comment->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'comment.deleted',
            'target_id' => $comment->id,
        ]);
    }

    public function test_comment_notifications_notify_valid_participants_respect_deny_and_update_bell_polling(): void
    {
        Storage::fake('local');

        $admin = $this->createUserWithRole('Administrador');
        $usuarioA = $this->createUserWithRole('Jefatura', ['name' => 'Usuario A']);
        $usuarioB = $this->createUserWithRole('Colaborador', ['name' => 'Usuario B']);
        $usuarioC = $this->createUserWithRole('Colaborador', ['name' => 'Usuario C']);
        $usuarioE = $this->createUserWithRole('Colaborador', ['name' => 'Usuario E']);

        $folder = Folder::create(['name' => 'Contratos', 'created_by' => $admin->id]);
        $this->permissions->grantAccess($folder, $usuarioA, $admin);
        $this->permissions->grantAccess($folder, $usuarioB, $admin);
        $this->permissions->grantAccess($folder, $usuarioC, $admin);
        $this->permissions->grantAccess($folder, $usuarioE, $admin);

        // Usuario A sube el documento.
        $upload = $this->actingAs($usuarioA)->postJson(route('documents.store', $folder), [
            'file' => UploadedFile::fake()->create('Contrato_Marco.pdf', 20, 'application/pdf'),
        ])->assertCreated();

        $doc = Document::findOrFail($upload->json('id'));

        // Usuario C y Usuario E comentan primero; luego Usuario C recibe DENY en la carpeta.
        $this->actingAs($usuarioC)->post(route('comments.store', $doc), ['body' => 'Primer aporte C'])->assertRedirect();
        $this->actingAs($usuarioE)->post(route('comments.store', $doc), ['body' => 'Primer aporte E'])->assertRedirect();

        $this->permissions->denyAccess($folder, $usuarioC, $admin);
        Notification::query()->delete();

        // Usuario B comenta el documento.
        $this->actingAs($usuarioB)
            ->post(route('comments.store', $doc), ['body' => 'Revisión completada por B'])
            ->assertRedirect(route('documents.show', $doc));

        // Usuario A (creador) y Usuario E (comentarista previo activo con acceso) reciben notificación;
        // Usuario B (autor del comentario) y Usuario C (con DENY en carpeta) NO reciben notificación.
        $this->assertDatabaseHas('notifications', ['user_id' => $usuarioA->id]);
        $this->assertDatabaseHas('notifications', ['user_id' => $usuarioE->id]);
        $this->assertDatabaseMissing('notifications', ['user_id' => $usuarioB->id]);
        $this->assertDatabaseMissing('notifications', ['user_id' => $usuarioC->id]);

        $notifA = Notification::where('user_id', $usuarioA->id)->firstOrFail();
        $expectedUrl = route('documents.show', $doc).'#comments';

        $this->assertStringContainsString('Usuario B', (string) $notifA->body);
        $this->assertStringContainsString('Contrato_Marco.pdf', (string) $notifA->body);
        $this->assertSame($expectedUrl, $notifA->data['url'] ?? null);

        // Endpoint de polling y campanita del topbar para Usuario A reflejan unread_count = 1 y URL al documento.
        $this->actingAs($usuarioA)
            ->getJson(route('notifications.unread-count'))
            ->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('notifications.0.id', $notifA->id)
            ->assertJsonPath('notifications.0.url', $expectedUrl);

        $this->actingAs($usuarioA)
            ->get(route('home'))
            ->assertOk()
            ->assertSee('sdrNotificationBell(', false)
            ->assertSee('Usuario B comentó en')
            ->assertSee('Contrato_Marco.pdf');

        $this->actingAs($usuarioA)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('Usuario B comentó en')
            ->assertSee(route('notifications.open', $notifA), false);

        // Otro usuario no puede abrir ni marcar notificación ajena.
        $this->actingAs($usuarioB)
            ->get(route('notifications.open', $notifA))
            ->assertForbidden();

        // Al hacer clic para abrir la notificación individual, se marca leída y redirige al documento#comments.
        $this->actingAs($usuarioA)
            ->get(route('notifications.open', $notifA))
            ->assertRedirect($expectedUrl);

        $this->assertNotNull($notifA->fresh()->read_at);

        $this->actingAs($usuarioA)
            ->getJson(route('notifications.unread-count'))
            ->assertOk()
            ->assertJsonPath('unread_count', 0);
    }

    public function test_admin_comment_notifies_authorized_folder_collaborators_and_excludes_denied_users(): void
    {
        Storage::fake('local');

        $admin = $this->createUserWithRole('Administrador', ['name' => 'Admin Publicador']);
        $colaboradorA = $this->createUserWithRole('Colaborador', ['name' => 'Colaborador A']);
        $colaboradorB = $this->createUserWithRole('Colaborador', ['name' => 'Colaborador B']);

        $folder = Folder::create(['name' => 'Normativas', 'created_by' => $admin->id]);
        $this->permissions->grantAccess($folder, $colaboradorA, $admin);
        $this->permissions->denyAccess($folder, $colaboradorB, $admin);

        // Administrador sube y comenta el documento (incluso sin que Colaborador A haya comentado antes).
        $upload = $this->actingAs($admin)->postJson(route('documents.store', $folder), [
            'file' => UploadedFile::fake()->create('Circular_Interna.pdf', 12, 'application/pdf'),
        ])->assertCreated();

        $doc = Document::findOrFail($upload->json('id'));

        $this->actingAs($admin)
            ->post(route('comments.store', $doc), ['body' => 'Lectura obligatoria para el equipo.'])
            ->assertRedirect(route('documents.show', $doc));

        // Colaborador A recibe la notificación; Administrador (autor del comentario) y Colaborador B (DENY) no reciben nada.
        $this->assertDatabaseHas('notifications', ['user_id' => $colaboradorA->id]);
        $this->assertDatabaseMissing('notifications', ['user_id' => $admin->id]);
        $this->assertDatabaseMissing('notifications', ['user_id' => $colaboradorB->id]);

        $notifA = Notification::where('user_id', $colaboradorA->id)->firstOrFail();

        // Campanita, barra lateral (enlace + badge) e historial reflejan unread_count = 1 para Colaborador A.
        $this->actingAs($colaboradorA)
            ->getJson(route('notifications.unread-count'))
            ->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('notifications.0.url', route('documents.show', $doc).'#comments');

        $this->actingAs($colaboradorA)
            ->get(route('home'))
            ->assertOk()
            ->assertSee(route('notifications.index'), false)
            ->assertSee('sdr-notif-badge', false)
            ->assertSee('sdr-notif-dropdown', false);

        $this->actingAs($colaboradorA)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertDontSee('Historial de notificaciones')
            ->assertSee('1 aviso')
            ->assertSee('1 sin leer')
            ->assertSee('Admin Publicador comentó en')
            ->assertSee('Circular_Interna.pdf')
            ->assertSee(route('notifications.open', $notifA), false);

        $this->actingAs($colaboradorA)
            ->get(route('notifications.index', ['filter' => 'unread']))
            ->assertOk()
            ->assertSee('Circular_Interna.pdf');

        // Colaborador B con DENY no recibe notificación alguna.
        $this->actingAs($colaboradorB)
            ->getJson(route('notifications.unread-count'))
            ->assertOk()
            ->assertJsonPath('unread_count', 0);
    }

    public function test_document_deletion_cleans_notifications_and_stale_notifications_show_deleted_state_without_404(): void
    {
        Storage::fake('local');

        $admin = $this->createUserWithRole('Administrador', ['name' => 'Admin Limpieza']);
        $colaborador = $this->createUserWithRole('Colaborador', ['name' => 'Colab Limpieza']);

        $folder = Folder::create(['name' => 'Operaciones', 'created_by' => $admin->id]);
        $this->permissions->grantAccess($folder, $colaborador, $admin);

        // Documento 1: se envía a papelera (soft-delete) y debe limpiar sus notificaciones vinculadas.
        $upload1 = $this->actingAs($admin)->postJson(route('documents.store', $folder), [
            'file' => UploadedFile::fake()->create('Guia_Operativa.pdf', 15, 'application/pdf'),
        ])->assertCreated();
        $trashedDoc = Document::findOrFail($upload1->json('id'));

        $this->actingAs($admin)
            ->post(route('comments.store', $trashedDoc), ['body' => 'Revisar sección 2'])
            ->assertRedirect();

        $this->assertDatabaseHas('notifications', ['user_id' => $colaborador->id]);

        $this->actingAs($admin)->delete(route('documents.destroy', $trashedDoc))->assertRedirect();
        $this->assertSame(0, Notification::where('user_id', $colaborador->id)->count());

        // Documento 2: se elimina permanentemente (forceDelete) y también limpia sus notificaciones.
        $upload2 = $this->actingAs($admin)->postJson(route('documents.store', $folder), [
            'file' => UploadedFile::fake()->create('Manual_Purgado.pdf', 15, 'application/pdf'),
        ])->assertCreated();
        $purgedDoc = Document::findOrFail($upload2->json('id'));

        $this->actingAs($admin)
            ->post(route('comments.store', $purgedDoc), ['body' => 'Versión temporal'])
            ->assertRedirect();
        $this->assertDatabaseHas('notifications', ['user_id' => $colaborador->id]);

        $purgedDoc->forceDelete();
        $this->assertSame(0, Notification::where('user_id', $colaborador->id)->count());

        // Respaldo histórico: si existe una notificación antigua apuntando a un documento borrado o inexistente.
        $staleMissingNotif = Notification::create([
            'user_id' => $colaborador->id,
            'type' => 'comment.created',
            'title' => 'Comentario antiguo inexistente',
            'body' => 'Aviso sobre archivo borrado',
            'data' => [
                'document_id' => 999999,
                'url' => url('/documents/999999#comments'),
            ],
        ]);

        $staleTrashedNotif = Notification::create([
            'user_id' => $colaborador->id,
            'type' => 'comment.created',
            'title' => 'Comentario en documento en papelera',
            'body' => 'Aviso sobre archivo en papelera',
            'data' => [
                'document_id' => $trashedDoc->id,
                'url' => route('documents.show', $trashedDoc).'#comments',
            ],
        ]);

        // Campana JSON marca ambos como no disponibles con etiqueta "Documento eliminado".
        $this->actingAs($colaborador)
            ->getJson(route('notifications.unread-count'))
            ->assertOk()
            ->assertJsonPath('unread_count', 2)
            ->assertJsonPath('notifications.0.is_available', false)
            ->assertJsonPath('notifications.0.unavailable_label', 'Documento eliminado')
            ->assertJsonPath('notifications.0.open_url', null);

        // Bandeja completa muestra "Documento eliminado", deshabilita Abrir (sin enlace activo) y permite marcar leída o eliminar.
        $this->actingAs($colaborador)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('Documento eliminado')
            ->assertSee('disabled aria-disabled="true"', false)
            ->assertDontSee(route('notifications.open', $staleMissingNotif), false)
            ->assertDontSee(route('notifications.open', $staleTrashedNotif), false)
            ->assertSee(route('notifications.destroy', $staleMissingNotif), false);

        // Abrir ruta directa de notificación o de documento eliminado redirige con flash informativo sin 404.
        $this->actingAs($colaborador)
            ->get(route('notifications.open', $staleMissingNotif))
            ->assertRedirect(route('notifications.index'))
            ->assertSessionHas('info', 'El documento asociado ya fue eliminado del repositorio.');

        $this->actingAs($colaborador)
            ->get(route('documents.show', 999999))
            ->assertRedirect(route('folders.index'))
            ->assertSessionHas('info', 'El documento asociado ya fue eliminado del repositorio.');

        $this->actingAs($colaborador)
            ->get(route('documents.show', $trashedDoc))
            ->assertRedirect(route('folders.index'))
            ->assertSessionHas('info', 'El documento asociado ya fue eliminado del repositorio.');

        // Se puede eliminar la notificación histórica desde su endpoint dedicado.
        $this->actingAs($colaborador)
            ->delete(route('notifications.destroy', $staleTrashedNotif))
            ->assertRedirect();
        $this->assertDatabaseMissing('notifications', ['id' => $staleTrashedNotif->id]);
    }

    public function test_restoring_trashed_document_respects_deny_and_denies_active_notification_leak(): void
    {
        Storage::fake('local');

        $admin = $this->createUserWithRole('Administrador', ['name' => 'Admin Auditoria']);
        $colaborador = $this->createUserWithRole('Colaborador', ['name' => 'Colab Restringido']);

        $folder = Folder::create(['name' => 'Confidencial', 'created_by' => $admin->id]);
        $this->permissions->grantAccess($folder, $colaborador, $admin);

        // 1. Documento restaurado tras aplicar DENY al creador NO debe notificar al creador bloqueado.
        $upload1 = $this->actingAs($colaborador)->postJson(route('documents.store', $folder), [
            'file' => UploadedFile::fake()->create('Planilla_Restaurar.pdf', 12, 'application/pdf'),
        ])->assertCreated();
        $restoredDoc = Document::findOrFail($upload1->json('id'));

        $this->actingAs($admin)->delete(route('documents.destroy', $restoredDoc))->assertRedirect();
        $this->permissions->denyAccess($folder, $colaborador, $admin);

        $this->actingAs($admin)->post(route('admin.trash.restore', $restoredDoc))->assertRedirect();
        $this->assertSame(0, Notification::where('user_id', $colaborador->id)->count());

        // 2. Si existía una notificación previa sobre documento activo cuya carpeta ahora tiene DENY,
        // debe ocultarse completamente en campana, bandeja y contadores sin filtrar el nombre del archivo.
        $this->permissions->revokeAccess($folder, $colaborador);
        $this->permissions->grantAccess($folder, $colaborador, $admin);

        $upload2 = $this->actingAs($admin)->postJson(route('documents.store', $folder), [
            'file' => UploadedFile::fake()->create('Nomina_Privada_2026.pdf', 12, 'application/pdf'),
        ])->assertCreated();
        $activeSecretDoc = Document::findOrFail($upload2->json('id'));

        $this->actingAs($admin)
            ->post(route('comments.store', $activeSecretDoc), ['body' => 'Revisar confidencial'])
            ->assertRedirect();

        $this->assertSame(1, Notification::where('user_id', $colaborador->id)->count());
        $notif = Notification::where('user_id', $colaborador->id)->firstOrFail();

        $this->permissions->denyAccess($folder, $colaborador, $admin);

        $this->actingAs($colaborador)
            ->getJson(route('notifications.unread-count'))
            ->assertOk()
            ->assertJsonPath('unread_count', 0)
            ->assertJsonCount(0, 'notifications');

        $this->actingAs($colaborador)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('0 avisos')
            ->assertDontSee('Nomina_Privada_2026.pdf');

        $this->actingAs($colaborador)
            ->get(route('notifications.open', $notif))
            ->assertRedirect(route('notifications.index'))
            ->assertSessionHas('error');
    }

    public function test_csv_export_neutralizes_formula_injection(): void
    {
        $admin = $this->createUserWithRole('Administrador', [
            'name' => '=CMD|"/C calc"!A0',
            'email' => 'csv-sec@sdr.local',
        ]);

        AuditLog::create([
            'actor_id' => $admin->id,
            'actor_name' => '=HYPERLINK("http://evil.example","Click")',
            'actor_email' => '+1+1@evil.local',
            'action' => 'document.viewed',
            'target_type' => Document::class,
            'target_id' => 777,
            'target_label' => '@SUM(1+1)',
            'ip_address' => '127.0.0.1',
            'created_at' => now(),
        ]);

        $csvResponse = $this->actingAs($admin)
            ->get(route('audit-logs.export', ['action' => 'document.viewed']))
            ->assertOk();

        $csv = $csvResponse->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'+1+1@evil.local", $csv);
        $this->assertStringContainsString("'@SUM(1+1)", $csv);
    }
}
