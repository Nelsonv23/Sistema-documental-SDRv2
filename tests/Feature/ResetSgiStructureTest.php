<?php

namespace Tests\Feature;

use App\Console\Commands\ResetSgiStructureCommand;
use App\Models\AuditLog;
use App\Models\Comment;
use App\Models\Document;
use App\Models\Folder;
use App\Models\FolderPermission;
use App\Models\Notification;
use App\Models\User;
use App\Services\FolderPermissionService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ResetSgiStructureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_reset_sgi_structure_requires_force_when_non_interactive(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->syncRoles(['Administrador']);

        $legacyFolder = Folder::create(['name' => 'Carpeta Antigua', 'created_by' => $admin->id]);

        $this->artisan('sdr:reset-sgi-structure')
            ->expectsConfirmation(
                'Esta operación eliminará permanentemente todas las carpetas, documentos, versiones y comentarios existentes (conservando usuarios, roles y auditoría). ¿Deseas continuar?',
                'no'
            )
            ->assertFailed();

        $this->artisan('sdr:reset-sgi-structure', ['--no-interaction' => true])
            ->assertFailed();

        $this->assertDatabaseHas('folders', ['id' => $legacyFolder->id, 'name' => 'Carpeta Antigua']);
    }

    public function test_reset_sgi_structure_cleans_documents_creates_13_official_sgi_areas_with_materialized_paths_and_preserves_users(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create([
            'name' => 'Admin SGI',
            'email' => 'admin@sdr.local',
            'is_active' => true,
        ]);
        $admin->syncRoles(['Administrador']);

        $colaborador = User::factory()->create([
            'name' => 'Colaborador SGI',
            'email' => 'colab@sdr.local',
            'is_active' => true,
        ]);
        $colaborador->syncRoles(['Colaborador']);

        // Crear datos previos, documento físico y avatar para validar preservación de avatares.
        $oldFolder = Folder::create(['name' => 'Temporal', 'created_by' => $admin->id]);
        app(FolderPermissionService::class)->grantAccess($oldFolder, $colaborador, $admin);

        $upload = $this->actingAs($admin)->postJson(route('documents.store', $oldFolder), [
            'file' => UploadedFile::fake()->create('Borrador.pdf', 12, 'application/pdf'),
        ])->assertCreated();
        $oldDoc = Document::findOrFail($upload->json('id'));
        $oldStorageKey = $oldDoc->currentVersion->storage_key;

        Comment::create([
            'document_id' => $oldDoc->id,
            'user_id' => $colaborador->id,
            'body' => 'Comentario previo',
        ]);

        Notification::create([
            'user_id' => $colaborador->id,
            'type' => 'comment.created',
            'title' => 'Notificación previa',
            'body' => 'Comentario en documento previo',
            'data' => [
                'document_id' => $oldDoc->id,
                'url' => route('documents.show', $oldDoc).'#comments',
            ],
        ]);

        Storage::disk('local')->put('avatars/admin-avatar.png', 'avatar-bytes');
        Storage::disk('local')->assertExists($oldStorageKey);

        $priorAuditCount = AuditLog::count();

        // Ejecutar comando oficial con --force.
        $this->artisan('sdr:reset-sgi-structure', ['--force' => true])
            ->assertSuccessful();

        // Limpieza completa de tablas y archivos de documentos (preservando avatars y usuarios/roles).
        Storage::disk('local')->assertMissing($oldStorageKey);
        Storage::disk('local')->assertExists('avatars/admin-avatar.png');
        $this->assertSame(0, Document::count());
        $this->assertSame(0, Comment::count());
        $this->assertSame(0, Notification::count());
        $this->assertSame(0, FolderPermission::count());
        $this->assertDatabaseMissing('folders', ['name' => 'Temporal']);

        // Usuarios, roles y bitácora previa intactos.
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'email' => 'admin@sdr.local']);
        $this->assertDatabaseHas('users', ['id' => $colaborador->id, 'email' => 'colab@sdr.local']);
        $this->assertTrue($admin->fresh()->hasRole('Administrador'));
        $this->assertTrue($colaborador->fresh()->hasRole('Colaborador'));

        // Exactamente 13 áreas raíz y 114 carpetas totales con path materializado válido.
        $rootAreas = Folder::query()->whereNull('parent_id')->orderBy('id')->get();
        $this->assertCount(13, $rootAreas);
        $this->assertSame(array_keys(ResetSgiStructureCommand::SGI_HIERARCHY), $rootAreas->pluck('name')->all());
        $this->assertSame(114, Folder::count());

        foreach (Folder::all() as $folder) {
            $this->assertSame($admin->id, (int) $folder->created_by);
            $this->assertNotEmpty($folder->path);
            $this->assertStringEndsWith('/'.$folder->id.'/', (string) $folder->path);
        }

        // Verificación puntual de ramas de 3 niveles y paths materializados.
        $sst = Folder::whereNull('parent_id')->where('name', 'Sistema de Gestión de SST')->firstOrFail();
        $legalSeg = Folder::where('parent_id', $sst->id)->where('name', '4.- Cumplimiento Legal Seguridad')->firstOrFail();
        $ley16744 = Folder::where('parent_id', $legalSeg->id)->where('name', '4.- Cumplimiento Ley 16.744')->firstOrFail();
        $this->assertSame('/'.$sst->id.'/'.$legalSeg->id.'/'.$ley16744->id.'/', $ley16744->path);

        $contratos = Folder::whereNull('parent_id')->where('name', 'Contratos / Proyectos')->firstOrFail();
        $zonaNorte = Folder::where('parent_id', $contratos->id)->where('name', 'Zona Norte')->firstOrFail();
        $oficinaTec = Folder::where('parent_id', $zonaNorte->id)->where('name', 'Oficina Técnica')->firstOrFail();
        $this->assertSame('/'.$contratos->id.'/'.$zonaNorte->id.'/'.$oficinaTec->id.'/', $oficinaTec->path);

        // Evento de auditoría registrado conservando historial previo.
        $this->assertSame($priorAuditCount + 1, AuditLog::count());
        $resetLog = AuditLog::where('action', 'system.structure_reset')->latest('id')->firstOrFail();
        $this->assertSame('Estructura SGI reinicializada', $resetLog->actionLabel());
        $this->assertSame(13, $resetLog->metadata['root_areas']);
        $this->assertSame(114, $resetLog->metadata['folders_created']);

        // Idempotencia: segunda ejecución mantiene exactamente 13 áreas y 114 carpetas sin duplicados.
        $this->artisan('sdr:reset-sgi-structure', ['--force' => true])
            ->assertSuccessful();

        $this->assertSame(13, Folder::query()->whereNull('parent_id')->count());
        $this->assertSame(114, Folder::count());
    }
}
