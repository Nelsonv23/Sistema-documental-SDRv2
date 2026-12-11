<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Comment;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Folder;
use App\Models\Notification;
use App\Models\User;
use App\Services\FolderPermissionService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentExplorerTest extends TestCase
{
    use RefreshDatabase;

    private FolderPermissionService $permissions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->permissions = app(FolderPermissionService::class);
    }

    private function createUserWithRole(string $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->syncRoles([$role]);

        return $user;
    }

    public function test_folder_creation_and_permission_management_authorization(): void
    {
        $admin = $this->createUserWithRole('Administrador');
        $jefatura = $this->createUserWithRole('Jefatura');
        $colaborador = $this->createUserWithRole('Colaborador');

        $root = Folder::create(['name' => 'Operaciones', 'created_by' => $admin->id]);
        $this->permissions->grantAccess($root, 'Jefatura');
        $this->permissions->grantAccess($root, 'Colaborador');

        // Colaborador no puede crear raíz ni administrar permisos, pero sí subcarpetas donde tiene acceso.
        $this->actingAs($colaborador)
            ->post(route('folders.store'), ['name' => 'Raíz Prohibida'])
            ->assertForbidden();

        $this->actingAs($colaborador)
            ->get(route('folders.permissions', $root))
            ->assertForbidden();

        $this->actingAs($colaborador)
            ->post(route('folders.store'), ['name' => 'Subcarpeta Colaborador', 'parent_id' => $root->id])
            ->assertRedirect(route('folders.show', $root));

        // Jefatura con acceso puede gestionar permisos.
        $this->actingAs($jefatura)
            ->get(route('folders.permissions', $root))
            ->assertOk();

        $this->actingAs($jefatura)
            ->post(route('folders.permissions.store', $root), [
                'subject_type' => 'user',
                'subject_id' => $colaborador->id,
                'access' => 'deny',
            ])
            ->assertRedirect(route('folders.permissions', $root));

        $this->actingAs($colaborador)
            ->get(route('folders.show', $root))
            ->assertForbidden();
    }

    public function test_upload_stores_uuid_in_private_disk_and_releases_session(): void
    {
        Storage::fake('local');

        $colaborador = $this->createUserWithRole('Colaborador');
        $folder = Folder::create(['name' => 'Contratos']);
        $this->permissions->grantAccess($folder, $colaborador);

        $file = UploadedFile::fake()->create('Contrato_2026.pdf', 120, 'application/pdf');

        $response = $this->actingAs($colaborador)
            ->postJson(route('documents.store', $folder), [
                'file' => $file,
            ]);

        $response->assertCreated()
            ->assertJsonPath('name', 'Contrato_2026.pdf')
            ->assertJsonPath('previewable', true);

        $document = Document::findOrFail($response->json('id'));
        $version = $document->currentVersion;

        $this->assertNotNull($version);
        $this->assertStringStartsWith('documents/', $version->storage_key);
        $this->assertStringNotContainsString('Contrato_2026', $version->storage_key);
        $this->assertSame(64, strlen((string) $version->sha256));
        Storage::disk('local')->assertExists($version->storage_key);
        $this->assertFileDoesNotExist(public_path('storage/'.$version->storage_key));
    }

    public function test_duplicate_detection_replace_and_keep_both_strategies(): void
    {
        Storage::fake('local');

        $user = $this->createUserWithRole('Jefatura');
        $folder = Folder::create(['name' => 'Políticas']);
        $this->permissions->grantAccess($folder, $user);

        $firstFile = UploadedFile::fake()->createWithContent('Manual.pdf', 'contenido-v1');
        $this->actingAs($user)
            ->postJson(route('documents.store', $folder), ['file' => $firstFile])
            ->assertCreated();

        $document = Document::where('folder_id', $folder->id)->where('name', 'Manual.pdf')->firstOrFail();
        $v1 = $document->currentVersion;

        // check-duplicate detecta el archivo existente.
        $this->actingAs($user)
            ->postJson(route('documents.check-duplicate', $folder), ['name' => 'Manual.pdf'])
            ->assertOk()
            ->assertJson([
                'duplicate' => true,
                'document_id' => $document->id,
                'name' => 'Manual.pdf',
            ]);

        // Estrategia reject devuelve 409 Conflict.
        $duplicateFile = UploadedFile::fake()->createWithContent('Manual.pdf', 'contenido-v2');
        $this->actingAs($user)
            ->postJson(route('documents.store', $folder), [
                'file' => $duplicateFile,
                'conflict_strategy' => 'reject',
            ])
            ->assertStatus(409)
            ->assertJsonPath('duplicate', true);

        // Estrategia replace crea nueva versión activa y conserva el binario previo.
        $this->actingAs($user)
            ->postJson(route('documents.store', $folder), [
                'file' => UploadedFile::fake()->createWithContent('Manual.pdf', 'contenido-v2'),
                'conflict_strategy' => 'replace',
            ])
            ->assertCreated()
            ->assertJsonPath('version_number', 2);

        $document->refresh();
        $v2 = $document->currentVersion;

        $this->assertSame(2, $document->versions()->count());
        $this->assertFalse($v1->fresh()->is_active);
        $this->assertTrue($v2->is_active);
        $this->assertSame($v2->id, $document->current_version_id);
        Storage::disk('local')->assertExists($v1->storage_key);
        Storage::disk('local')->assertExists($v2->storage_key);

        // Estrategia keep_both crea documento paralelo "Manual (1).pdf".
        $this->actingAs($user)
            ->postJson(route('documents.store', $folder), [
                'file' => UploadedFile::fake()->createWithContent('Manual.pdf', 'contenido-copia'),
                'conflict_strategy' => 'keep_both',
            ])
            ->assertCreated()
            ->assertJsonPath('name', 'Manual (1).pdf');
    }

    public function test_preview_versus_download_and_authorization(): void
    {
        Storage::fake('local');

        $allowed = $this->createUserWithRole('Colaborador');
        $blocked = $this->createUserWithRole('Colaborador');

        $folder = Folder::create(['name' => 'Archivos']);
        $this->permissions->grantAccess($folder, $allowed);

        $pdfResponse = $this->actingAs($allowed)->postJson(route('documents.store', $folder), [
            'file' => UploadedFile::fake()->create('Ficha.pdf', 10, 'application/pdf'),
        ])->assertCreated();

        $docxResponse = $this->actingAs($allowed)->postJson(route('documents.store', $folder), [
            'file' => UploadedFile::fake()->create(
                'Planilla.docx',
                10,
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
            ),
        ])->assertCreated();

        $pdf = Document::findOrFail($pdfResponse->json('id'));
        $docx = Document::findOrFail($docxResponse->json('id'));

        $previewPdf = $this->actingAs($allowed)->get(route('documents.preview', $pdf));
        $previewPdf->assertOk();
        $this->assertStringContainsString('inline', (string) $previewPdf->headers->get('Content-Disposition'));

        $downloadDocx = $this->actingAs($allowed)->get(route('documents.download', $docx));
        $downloadDocx->assertOk();
        $this->assertStringContainsString('attachment', (string) $downloadDocx->headers->get('Content-Disposition'));

        // Incluso entrando a preview con docx, fuerza descarga directa (attachment).
        $previewDocx = $this->actingAs($allowed)->get(route('documents.preview', $docx));
        $previewDocx->assertOk();
        $this->assertStringContainsString('attachment', (string) $previewDocx->headers->get('Content-Disposition'));

        // Usuario sin acceso recibe 403 en subida, preview, descarga y eliminación.
        $this->actingAs($blocked)
            ->postJson(route('documents.store', $folder), [
                'file' => UploadedFile::fake()->create('Intento.pdf', 10, 'application/pdf'),
            ])
            ->assertForbidden();
        $this->actingAs($blocked)->get(route('documents.preview', $pdf))->assertForbidden();
        $this->actingAs($blocked)->get(route('documents.download', $pdf))->assertForbidden();
        $this->actingAs($blocked)->delete(route('documents.destroy', $pdf))->assertForbidden();
    }

    public function test_hybrid_search_respects_folder_permissions_and_filters(): void
    {
        Storage::fake('local');

        $author = $this->createUserWithRole('Jefatura');
        $colaborador = $this->createUserWithRole('Colaborador');

        $allowedRoot = Folder::create(['name' => 'Comercial']);
        $allowedChild = Folder::create(['name' => 'Licitaciones', 'parent_id' => $allowedRoot->id]);
        $deniedChild = Folder::create(['name' => 'Confidencial', 'parent_id' => $allowedRoot->id]);

        $this->permissions->grantAccess($allowedRoot, 'Jefatura');
        $this->permissions->grantAccess($allowedRoot, 'Colaborador');
        $this->permissions->denyAccess($deniedChild, $colaborador);

        $this->actingAs($author)->postJson(route('documents.store', $allowedChild), [
            'file' => UploadedFile::fake()->create('R-01 Propuesta Cliente.pdf', 10, 'application/pdf'),
        ])->assertCreated();

        $this->actingAs($author)->postJson(route('documents.store', $deniedChild), [
            'file' => UploadedFile::fake()->create('R-01 Secreto Comercial.pdf', 10, 'application/pdf'),
        ])->assertCreated();

        $response = $this->actingAs($colaborador)->get(route('documents.search', [
            'q' => 'R-01',
            'folder_id' => $allowedRoot->id,
            'include_subfolders' => '1',
            'extension' => 'pdf',
        ]));

        $response->assertOk()
            ->assertSee('R-01 Propuesta Cliente.pdf')
            ->assertDontSee('R-01 Secreto Comercial.pdf');
    }

    public function test_search_supports_case_insensitive_partial_matches_and_respects_deny_permissions(): void
    {
        Storage::fake('local');

        $author = $this->createUserWithRole('Jefatura');
        $colaborador = $this->createUserWithRole('Colaborador');

        $allowedRoot = Folder::create(['name' => 'Legal']);
        $allowedSub = Folder::create(['name' => 'Vigentes', 'parent_id' => $allowedRoot->id]);
        $deniedSub = Folder::create(['name' => 'Restringidos', 'parent_id' => $allowedRoot->id]);

        $this->permissions->grantAccess($allowedRoot, 'Jefatura');
        $this->permissions->grantAccess($allowedRoot, 'Colaborador');
        $this->permissions->denyAccess($deniedSub, $colaborador);

        $this->actingAs($author)->postJson(route('documents.store', $allowedSub), [
            'file' => UploadedFile::fake()->create('Contratos 2026.pdf', 10, 'application/pdf'),
        ])->assertCreated();

        $this->actingAs($author)->postJson(route('documents.store', $allowedSub), [
            'file' => UploadedFile::fake()->create('Presupuesto_2026.pdf', 10, 'application/pdf'),
        ])->assertCreated();

        $this->actingAs($author)->postJson(route('documents.store', $deniedSub), [
            'file' => UploadedFile::fake()->create('Contratos 2026 Confidenciales.pdf', 10, 'application/pdf'),
        ])->assertCreated();

        // Búsqueda en minúsculas encuentra título con mayúsculas en carpeta autorizada y excluye DENY.
        $this->actingAs($colaborador)
            ->get(route('documents.search', ['q' => 'contratos']))
            ->assertOk()
            ->assertSee('Contratos 2026.pdf')
            ->assertDontSee('Contratos 2026 Confidenciales.pdf')
            ->assertDontSee('Presupuesto_2026.pdf');

        // Subcadena parcial interna insensible a mayúsculas también encuentra el documento autorizado.
        $this->actingAs($colaborador)
            ->get(route('documents.search', ['q' => 'TrAtOs']))
            ->assertOk()
            ->assertSee('Contratos 2026.pdf')
            ->assertDontSee('Contratos 2026 Confidenciales.pdf');

        // Los comodines LIKE (% y _) se escapan literalmente.
        $this->actingAs($colaborador)
            ->get(route('documents.search', ['q' => '_']))
            ->assertOk()
            ->assertSee('Presupuesto_2026.pdf')
            ->assertDontSee('Contratos 2026.pdf');
    }

    public function test_clean_orphans_command_deletes_only_old_unreferenced_files(): void
    {
        Storage::fake('local');

        $user = $this->createUserWithRole('Administrador');
        $folder = Folder::create(['name' => 'Respaldo']);

        $uploaded = $this->actingAs($user)->postJson(route('documents.store', $folder), [
            'file' => UploadedFile::fake()->create('Valido.pdf', 10, 'application/pdf'),
        ])->assertCreated();

        $validDoc = Document::findOrFail($uploaded->json('id'));
        $validKey = $validDoc->currentVersion->storage_key;

        $oldOrphan = 'documents/orphan-old-uuid';
        $freshOrphan = 'documents/orphan-fresh-uuid';

        Storage::disk('local')->put($oldOrphan, 'old-data');
        Storage::disk('local')->put($freshOrphan, 'fresh-data');

        // Ajustar fecha de modificación del huérfano antiguo a hace 30 horas.
        $oldFullPath = Storage::disk('local')->path($oldOrphan);
        touch($oldFullPath, now()->subHours(30)->getTimestamp());

        $this->artisan('documents:clean-orphans')
            ->assertSuccessful();

        Storage::disk('local')->assertMissing($oldOrphan);
        Storage::disk('local')->assertExists($freshOrphan);
        Storage::disk('local')->assertExists($validKey);
    }

    public function test_explorer_index_renders_cleanly_without_kpi_cards_and_enforces_role_actions(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['name' => 'Ana Administradora', 'is_active' => true]);
        $admin->syncRoles(['Administrador']);

        $colaborador = User::factory()->create(['name' => 'Luis Colaborador', 'is_active' => true]);
        $colaborador->syncRoles(['Colaborador']);

        $rootAllowed = Folder::create(['name' => 'General', 'created_by' => $admin->id]);
        $hiddenRoot = Folder::create(['name' => 'Dirección Privada', 'created_by' => $admin->id]);
        $this->permissions->grantAccess($rootAllowed, 'Colaborador', $admin);

        // /explorer redirige limpiamente a /folders.
        $this->actingAs($admin)->get('/explorer')->assertRedirect(route('folders.index'));

        // Administrador ve Explorador puro sin KPI cards superiores y con botón Nueva carpeta.
        $this->actingAs($admin)
            ->get(route('folders.index'))
            ->assertOk()
            ->assertSee('Explorador documental')
            ->assertSee('Estructura de carpetas')
            ->assertSee('Carpetas autorizadas')
            ->assertSee('Nueva carpeta')
            ->assertSee('General')
            ->assertSee('Dirección Privada')
            ->assertDontSee('ta-kpi-card', false)
            ->assertDontSee('En Papelera');

        // Colaborador ve solo carpetas autorizadas, sin KPI cards ni Nueva carpeta.
        $this->actingAs($colaborador)
            ->get(route('folders.index'))
            ->assertOk()
            ->assertSee('Estructura de carpetas')
            ->assertSee('General')
            ->assertDontSee('Dirección Privada')
            ->assertDontSee('Nueva carpeta')
            ->assertDontSee('ta-kpi-card', false);
    }

    public function test_dashboard_displays_role_specific_kpis_hosting_quota_alerts_format_distribution_and_respects_deny(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['name' => 'Ana Administradora', 'is_active' => true]);
        $admin->syncRoles(['Administrador']);

        $jefatura = User::factory()->create(['name' => 'Sofía Jefatura', 'is_active' => true]);
        $jefatura->syncRoles(['Jefatura']);

        $colaborador = User::factory()->create(['name' => 'Luis Colaborador', 'is_active' => true]);
        $colaborador->syncRoles(['Colaborador']);

        User::factory()->create(['name' => 'Usuario Inactivo', 'is_active' => false]);

        $rootAllowed = Folder::create(['name' => 'Operaciones', 'created_by' => $admin->id]);
        $subDenied = Folder::create(['name' => 'Confidencial', 'parent_id' => $rootAllowed->id, 'created_by' => $admin->id]);
        $this->permissions->grantAccess($rootAllowed, 'Jefatura', $admin);
        $this->permissions->grantAccess($rootAllowed, 'Colaborador', $admin);
        $this->permissions->denyAccess($subDenied, $jefatura, $admin);
        $this->permissions->denyAccess($subDenied, $colaborador, $admin);

        // Subida propia del colaborador (PDF), de admin en carpeta permitida (DOCX) y en carpeta DENY (XLSX).
        $ownPdf = $this->actingAs($colaborador)->postJson(route('documents.store', $rootAllowed), [
            'file' => UploadedFile::fake()->createWithContent('Propio.pdf', str_repeat('a', 512000)),
        ])->assertCreated();

        $allowedDocx = $this->actingAs($admin)->postJson(route('documents.store', $rootAllowed), [
            'file' => UploadedFile::fake()->create(
                'Manual.docx',
                450,
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
            ),
        ])->assertCreated();

        $deniedXlsx = $this->actingAs($admin)->postJson(route('documents.store', $subDenied), [
            'file' => UploadedFile::fake()->create(
                'Nomina_Secreta.xlsx',
                50,
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            ),
        ])->assertCreated();

        // Documento antiguo (> 7 días) para diferenciar Novedades (7 días) vs Mis aportes (30 días).
        $docxModel = Document::findOrFail($allowedDocx->json('id'));
        Document::withoutTimestamps(function () use ($docxModel): void {
            $docxModel->forceFill([
                'created_at' => now()->subDays(12),
                'updated_at' => now()->subDays(12),
            ])->saveQuietly();
        });

        // Documento en papelera para métricas de Papelera del Administrador.
        $trashed = $this->actingAs($admin)->postJson(route('documents.store', $rootAllowed), [
            'file' => UploadedFile::fake()->createWithContent('Papelera.txt', str_repeat('t', 2048)),
        ])->assertCreated();
        $this->actingAs($admin)->delete(route('documents.destroy', $trashed->json('id')))->assertRedirect();

        // Comentarios: uno permitido y uno en documento de carpeta DENY.
        Comment::create([
            'document_id' => $ownPdf->json('id'),
            'user_id' => $colaborador->id,
            'body' => 'Comentario visible en operaciones',
        ]);
        Comment::create([
            'document_id' => $deniedXlsx->json('id'),
            'user_id' => $admin->id,
            'body' => 'Comentario secreto',
        ]);

        // Notificaciones sin leer para Jefatura y Colaborador.
        Notification::create([
            'user_id' => $jefatura->id,
            'type' => 'comment.created',
            'title' => 'Aviso Jefatura',
            'body' => 'Detalle',
            'data' => [],
        ]);
        Notification::create([
            'user_id' => $colaborador->id,
            'type' => 'comment.created',
            'title' => 'Aviso Colaborador',
            'body' => 'Detalle',
            'data' => [],
        ]);

        // Evento reciente de login fallido en últimas 24h.
        AuditLog::create([
            'actor_id' => null,
            'actor_email' => 'fallido@sdr.local',
            'action' => 'login_failed',
            'target_label' => 'fallido@sdr.local',
            'created_at' => now()->subHour(),
        ]);

        // Configurar cuota en 1 MB para validar cálculo de ocupación y alerta crítica >= 90%.
        config()->set('filesystems.hosting_quota_mb', 1);

        // 1. Dashboard Administrador: hosting quota >= 90%, usuarios, seguridad 24h, papelera, distribución y recientes.
        $adminDashboard = $this->actingAs($admin)->get(route('dashboard'))->assertOk();
        $adminDashboard->assertSee('Bienvenido/a, Ana Administradora')
            ->assertSee('Administrador')
            ->assertSee('Documentos activos')
            ->assertSee('usados')
            ->assertSee('disponibles')
            ->assertSee('Alerta: supera el 90% de cuota')
            ->assertSee('Usuarios activos')
            ->assertSee('1 desactivados')
            ->assertSee(route('admin.users.index'))
            ->assertSee('Seguridad (24h)')
            ->assertSee('1 fallido')
            ->assertSee(route('admin.audit-logs.index'))
            ->assertSee('En Papelera')
            ->assertSee(route('admin.trash.index'))
            ->assertSee('Distribución por formato')
            ->assertSee('3 documentos')
            ->assertDontSee('3 total')
            ->assertSee('#DC2626', false)
            ->assertSee('bg-red-600', false)
            ->assertSee('Documentos recientes autorizados')
            ->assertSee('Propio.pdf')
            ->assertSee('Nomina_Secreta.xlsx')
            ->assertSee('id="sdrPreviewModal"', false)
            ->assertSee('id="sdrPreviewPdfDirectLink"', false);

        // 2. Dashboard Jefatura: KPIs propios y respeto estricto de DENY en métricas y recientes.
        $jefaturaDashboard = $this->actingAs($jefatura)->get(route('dashboard'))->assertOk();
        $jefaturaDashboard->assertSee('Bienvenido/a, Sofía Jefatura')
            ->assertSee('Carpetas autorizadas')
            ->assertSee('Documentos recientes (7 días)')
            ->assertSee('Comentarios recientes (7 días)')
            ->assertSee('Notificaciones sin leer')
            ->assertSee('Propio.pdf')
            ->assertDontSee('Nomina_Secreta.xlsx')
            ->assertDontSee('En Papelera')
            ->assertViewHas('teamMetrics', function (array $metrics): bool {
                return $metrics['accessibleFoldersCount'] === 1
                    && $metrics['recentDocumentsCount'] === 1
                    && $metrics['recentCommentsCount'] === 1
                    && $metrics['unreadNotificationsCount'] === 1;
            });

        // 3. Dashboard Colaborador (también en /): excluye DENY de métricas, distribución y recientes.
        $colaboradorDashboard = $this->actingAs($colaborador)->get(route('home'))->assertOk();
        $colaboradorDashboard->assertSee('Bienvenido/a, Luis Colaborador')
            ->assertSee('Documentos disponibles')
            ->assertSee('Novedades (7 días)')
            ->assertSee('Mis aportes (30 días)')
            ->assertSee('Notificaciones sin leer')
            ->assertSee('Propio.pdf')
            ->assertSee('Manual.docx')
            ->assertSee('2 documentos')
            ->assertDontSee('2 total')
            ->assertSee('<strong style="color: var(--ta-text-primary);">1</strong>', false)
            ->assertDontSee('</strong> (50%)', false)
            ->assertDontSee('Nomina_Secreta.xlsx')
            ->assertDontSee('En Papelera')
            ->assertViewHas('teamMetrics', function (array $metrics): bool {
                return $metrics['accessibleDocumentsCount'] === 2
                    && $metrics['recentDocumentsCount'] === 1
                    && $metrics['myContributionsCount'] === 1
                    && $metrics['unreadNotificationsCount'] === 1;
            })
            ->assertViewHas('formatDistribution', function (array $dist): bool {
                return $dist['total'] === 2;
            });
    }

    public function test_two_panel_hierarchical_folder_tree_respects_deny_auto_expands_and_shows_counts(): void
    {
        Storage::fake('local');

        $admin = $this->createUserWithRole('Administrador');
        $colaborador = $this->createUserWithRole('Colaborador');

        $sgi = Folder::create(['name' => 'SGI', 'created_by' => $admin->id]);
        $calidad = Folder::create(['name' => 'Calidad', 'parent_id' => $sgi->id, 'created_by' => $admin->id]);
        $procedimientos = Folder::create(['name' => 'Procedimientos', 'parent_id' => $calidad->id, 'created_by' => $admin->id]);
        $restringida = Folder::create(['name' => 'Auditoria Interna', 'parent_id' => $sgi->id, 'created_by' => $admin->id]);

        $this->permissions->grantAccess($sgi, $colaborador, $admin);
        $this->permissions->denyAccess($restringida, $colaborador, $admin);

        // Subir un documento activo y uno enviado a papelera dentro de Procedimientos.
        $this->actingAs($admin)->postJson(route('documents.store', $procedimientos), [
            'file' => UploadedFile::fake()->create('PR-01.pdf', 10, 'application/pdf'),
        ])->assertCreated();
        $trashed = $this->actingAs($admin)->postJson(route('documents.store', $procedimientos), [
            'file' => UploadedFile::fake()->create('Obsoleto.pdf', 10, 'application/pdf'),
        ])->assertCreated();
        $this->actingAs($admin)->delete(route('documents.destroy', $trashed->json('id')))->assertRedirect();

        // En index (raíz): Admin ve el árbol, el filtro y conteos acumulados de la rama SGI (3 subcarpetas, 1 archivo activo).
        $this->actingAs($admin)
            ->get(route('folders.index'))
            ->assertOk()
            ->assertSee('Estructura de carpetas')
            ->assertSee('Filtrar carpeta...')
            ->assertSee('Ubicación:</span> Raíz', false)
            ->assertSee('3 subcarpetas')
            ->assertSee('1 archivo');

        // Colaborador en index ve conteo acumulado excluyendo Auditoria Interna (DENY): 2 subcarpetas, 1 archivo.
        $this->actingAs($colaborador)
            ->get(route('folders.index'))
            ->assertOk()
            ->assertSee('2 subcarpetas')
            ->assertSee('1 archivo')
            ->assertDontSee('Auditoria Interna');

        // Al abrir Calidad como Colaborador:
        // - Muestra árbol con SGI -> Calidad -> Procedimientos, auto-expande rama y resalta Calidad.
        // - Excluye Auditoria Interna (DENY) del árbol y del listado.
        // - Modal de nueva carpeta muestra ubicación jerárquica completa y conteo de archivos activos = 1.
        $response = $this->actingAs($colaborador)->get(route('folders.show', $calidad));

        $response->assertOk()
            ->assertSee('Estructura de carpetas')
            ->assertSee('sdr-folder-tree', false)
            ->assertSee('SGI')
            ->assertSee('Calidad')
            ->assertSee('Procedimientos')
            ->assertDontSee('Auditoria Interna')
            ->assertSee('Ubicación:</span> SGI / Calidad', false)
            ->assertSee('0 subcarpetas')
            ->assertSee('1 archivo')
            ->assertViewHas('expandedFolderIds', [$sgi->id, $calidad->id]);
    }

    public function test_preview_serves_inline_for_supported_formats_enforces_deny_and_logs_audit(): void
    {
        Storage::fake('local');

        $admin = $this->createUserWithRole('Administrador');
        $colaborador = $this->createUserWithRole('Colaborador', ['name' => 'Elena Morales']);

        $root = Folder::create(['name' => 'Repositorio', 'created_by' => $admin->id]);
        $deniedSub = Folder::create(['name' => 'Confidencial', 'parent_id' => $root->id, 'created_by' => $admin->id]);

        $this->permissions->grantAccess($root, 'Colaborador', $admin);
        $this->permissions->denyAccess($deniedSub, $colaborador, $admin);

        $pdfDoc = Document::findOrFail(
            $this->actingAs($admin)->postJson(route('documents.store', $root), [
                'file' => UploadedFile::fake()->create('Guia.pdf', 12, 'application/pdf'),
            ])->assertCreated()->json('id')
        );

        $txtDoc = Document::findOrFail(
            $this->actingAs($admin)->postJson(route('documents.store', $root), [
                'file' => UploadedFile::fake()->createWithContent('Notas.txt', 'Contenido UTF-8 ñandú'),
            ])->assertCreated()->json('id')
        );

        $imgDoc = Document::findOrFail(
            $this->actingAs($admin)->postJson(route('documents.store', $root), [
                'file' => UploadedFile::fake()->image('Diagrama.png', 100, 100),
            ])->assertCreated()->json('id')
        );

        $docxDoc = Document::findOrFail(
            $this->actingAs($admin)->postJson(route('documents.store', $root), [
                'file' => UploadedFile::fake()->create(
                    'Contrato.docx',
                    15,
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
                ),
            ])->assertCreated()->json('id')
        );

        $pptxDoc = Document::findOrFail(
            $this->actingAs($admin)->postJson(route('documents.store', $root), [
                'file' => UploadedFile::fake()->create(
                    'Presentacion.pptx',
                    20,
                    'application/vnd.openxmlformats-officedocument.presentationml.presentation'
                ),
            ])->assertCreated()->json('id')
        );

        $deniedTxt = Document::findOrFail(
            $this->actingAs($admin)->postJson(route('documents.store', $deniedSub), [
                'file' => UploadedFile::fake()->createWithContent('Secreto.txt', 'Solo admin'),
            ])->assertCreated()->json('id')
        );

        $deniedPptx = Document::findOrFail(
            $this->actingAs($admin)->postJson(route('documents.store', $deniedSub), [
                'file' => UploadedFile::fake()->create(
                    'Confidencial.pptx',
                    20,
                    'application/vnd.openxmlformats-officedocument.presentationml.presentation'
                ),
            ])->assertCreated()->json('id')
        );

        // PDF, TXT e imagen sirven inline con nosniff, cabeceras de iframe en mismo origen y registran document.viewed.
        $pdfRes = $this->actingAs($colaborador)->get(route('documents.preview', $pdfDoc))->assertOk();
        $this->assertStringContainsString('inline', (string) $pdfRes->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $pdfRes->headers->get('X-Content-Type-Options'));
        $this->assertSame('SAMEORIGIN', $pdfRes->headers->get('X-Frame-Options'));
        $this->assertStringContainsString("frame-ancestors 'self'", (string) $pdfRes->headers->get('Content-Security-Policy'));

        // La descarga directa conserva attachment con el nombre original del documento.
        $downloadRes = $this->actingAs($colaborador)->get(route('documents.download', $pdfDoc))->assertOk();
        $this->assertStringContainsString('attachment', (string) $downloadRes->headers->get('Content-Disposition'));
        $this->assertStringContainsString($pdfDoc->name, (string) $downloadRes->headers->get('Content-Disposition'));

        $txtRes = $this->actingAs($colaborador)->get(route('documents.preview', $txtDoc))->assertOk();
        $this->assertStringContainsString('inline', (string) $txtRes->headers->get('Content-Disposition'));
        $this->assertStringContainsString('text/plain', (string) $txtRes->headers->get('Content-Type'));
        $this->assertStringContainsString('UTF-8', strtoupper((string) $txtRes->headers->get('Content-Type')));

        $imgRes = $this->actingAs($colaborador)->get(route('documents.preview', $imgDoc))->assertOk();
        $this->assertStringContainsString('inline', (string) $imgRes->headers->get('Content-Disposition'));

        // Stream autenticado para visor cliente Mammoth en DOCX registra document.viewed.
        $this->actingAs($colaborador)
            ->get(route('documents.preview', ['document' => $docxDoc, 'viewer' => 'mammoth']))
            ->assertOk();

        // Stream autenticado inline para visor cliente JSZip en PPTX registra document.viewed.
        $pptxRes = $this->actingAs($colaborador)
            ->get(route('documents.preview', $pptxDoc))
            ->assertOk();
        $this->assertStringContainsString('inline', (string) $pptxRes->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $pptxRes->headers->get('X-Content-Type-Options'));

        foreach ([$pdfDoc->id, $txtDoc->id, $imgDoc->id, $docxDoc->id, $pptxDoc->id] as $viewedId) {
            $this->assertDatabaseHas('audit_logs', [
                'action' => 'document.viewed',
                'actor_id' => $colaborador->id,
                'target_id' => $viewedId,
            ]);
        }

        // Subcarpeta con DENY bloquea con 403 y no registra acceso exitoso.
        $this->actingAs($colaborador)
            ->get(route('documents.preview', $deniedTxt))
            ->assertForbidden();
        $this->actingAs($colaborador)
            ->get(route('documents.preview', $deniedPptx))
            ->assertForbidden();

        $this->assertSame(0, AuditLog::where('action', 'document.viewed')->whereIn('target_id', [$deniedTxt->id, $deniedPptx->id])->count());
    }

    public function test_explorer_search_and_detail_views_render_preview_controls_by_format(): void
    {
        Storage::fake('local');

        $admin = $this->createUserWithRole('Administrador', ['name' => 'Admin Visor']);
        $folder = Folder::create(['name' => 'Documentos Visor', 'created_by' => $admin->id]);

        $pdfDoc = Document::findOrFail(
            $this->actingAs($admin)->postJson(route('documents.store', $folder), [
                'file' => UploadedFile::fake()->create('Politica.pdf', 12, 'application/pdf'),
            ])->assertCreated()->json('id')
        );
        $docxDoc = Document::findOrFail(
            $this->actingAs($admin)->postJson(route('documents.store', $folder), [
                'file' => UploadedFile::fake()->create(
                    'Acta.docx',
                    14,
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
                ),
            ])->assertCreated()->json('id')
        );
        $pptxDoc = Document::findOrFail(
            $this->actingAs($admin)->postJson(route('documents.store', $folder), [
                'file' => UploadedFile::fake()->create(
                    'Slides.pptx',
                    18,
                    'application/vnd.openxmlformats-officedocument.presentationml.presentation'
                ),
            ])->assertCreated()->json('id')
        );
        $txtDoc = Document::findOrFail(
            $this->actingAs($admin)->postJson(route('documents.store', $folder), [
                'file' => UploadedFile::fake()->createWithContent('Bitacora.txt', 'Linea 1'),
            ])->assertCreated()->json('id')
        );
        $xlsxDoc = Document::findOrFail(
            $this->actingAs($admin)->postJson(route('documents.store', $folder), [
                'file' => UploadedFile::fake()->create(
                    'Matriz.xlsx',
                    20,
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                ),
            ])->assertCreated()->json('id')
        );
        $pptDoc = Document::findOrFail(
            $this->actingAs($admin)->postJson(route('documents.store', $folder), [
                'file' => UploadedFile::fake()->create('Antigua.ppt', 16, 'application/vnd.ms-powerpoint'),
            ])->assertCreated()->json('id')
        );

        // Explorador (folders.show): incluye modal y triggers Ver para PDF, DOCX, PPTX y TXT; no para XLSX ni PPT legado.
        $folderRes = $this->actingAs($admin)->get(route('folders.show', $folder))->assertOk();
        $folderRes->assertSee('id="sdrPreviewModal"', false)
            ->assertSee('data-doc-name="Politica.pdf"', false)
            ->assertSee('data-doc-name="Acta.docx"', false)
            ->assertSee('data-doc-name="Slides.pptx"', false)
            ->assertSee('data-doc-name="Bitacora.txt"', false)
            ->assertDontSee('data-doc-name="Matriz.xlsx"', false)
            ->assertDontSee('data-doc-name="Antigua.ppt"', false);

        // Búsqueda (documents.search): incluye modal y triggers Ver para formatos soportados.
        $searchRes = $this->actingAs($admin)->get(route('documents.search'))->assertOk();
        $searchRes->assertSee('id="sdrPreviewModal"', false)
            ->assertSee('data-preview-type="pdf"', false)
            ->assertSee('data-preview-type="docx"', false)
            ->assertSee('data-preview-type="pptx"', false)
            ->assertSee('data-preview-type="text"', false)
            ->assertDontSee('data-doc-name="Matriz.xlsx"', false)
            ->assertDontSee('data-doc-name="Antigua.ppt"', false);

        // Detalle (documents.show): PDF con iframe mismo origen sin sandbox, DOCX con Mammoth, PPTX con JSZip local, XLSX/PPT con aviso de descarga.
        $this->actingAs($admin)->get(route('documents.show', $pdfDoc))
            ->assertOk()
            ->assertSee('Vista previa del documento')
            ->assertSee('<iframe src="'.route('documents.preview', $pdfDoc).'"', false)
            ->assertDontSee('<iframe sandbox="allow-same-origin allow-scripts" src="'.route('documents.preview', $pdfDoc).'"', false)
            ->assertSee('Abrir PDF directamente')
            ->assertSee('Abrir en pestaña nueva');

        $this->actingAs($admin)->get(route('documents.show', $txtDoc))
            ->assertOk()
            ->assertSee('Vista previa del documento')
            ->assertSee('<iframe sandbox', false);

        $this->actingAs($admin)->get(route('documents.show', $docxDoc))
            ->assertOk()
            ->assertSee('Vista previa del documento')
            ->assertSee('id="sdr-detail-docx-preview"', false)
            ->assertSee('mammoth.browser.min.js');

        $this->actingAs($admin)->get(route('documents.show', $pptxDoc))
            ->assertOk()
            ->assertSee('Vista previa del documento')
            ->assertSee('id="sdr-detail-pptx-preview"', false)
            ->assertSee('vendor/jszip/jszip.min.js');

        $this->actingAs($admin)->get(route('documents.show', $xlsxDoc))
            ->assertOk()
            ->assertSee('Vista previa del documento')
            ->assertSee('Este formato requiere descarga directa')
            ->assertSee('Descargar archivo')
            ->assertSee('Autor: '.$admin->name);

        $this->actingAs($admin)->get(route('documents.show', $pptDoc))
            ->assertOk()
            ->assertSee('Vista previa del documento')
            ->assertSee('Este formato requiere descarga directa')
            ->assertSee('Descargar archivo');
    }

    public function test_sgi_areas_cumulative_counts_cascade_search_deny_isolation_and_quick_switcher(): void
    {
        Storage::fake('local');

        $admin = $this->createUserWithRole('Administrador');
        $colaborador = $this->createUserWithRole('Colaborador');

        $seguridad = Folder::create(['name' => 'Seguridad', 'created_by' => $admin->id]);
        $reglamentos = Folder::create(['name' => 'Reglamentos', 'parent_id' => $seguridad->id, 'created_by' => $admin->id]);
        $leyFolder = Folder::create(['name' => 'Ley 16.744', 'parent_id' => $reglamentos->id, 'created_by' => $admin->id]);
        $suspelFolder = Folder::create(['name' => 'SUSPEL', 'parent_id' => $reglamentos->id, 'created_by' => $admin->id]);
        $deniedSub = Folder::create(['name' => 'Incidencias Privadas', 'parent_id' => $seguridad->id, 'created_by' => $admin->id]);

        $operaciones = Folder::create(['name' => 'Operaciones', 'created_by' => $admin->id]);
        $contratosOps = Folder::create(['name' => 'Contratos Operativos', 'parent_id' => $operaciones->id, 'created_by' => $admin->id]);

        $direccion = Folder::create(['name' => 'Dirección Confidencial', 'created_by' => $admin->id]);
        $actasDir = Folder::create(['name' => 'Actas', 'parent_id' => $direccion->id, 'created_by' => $admin->id]);

        $this->permissions->grantAccess($seguridad, 'Colaborador', $admin);
        $this->permissions->grantAccess($operaciones, 'Colaborador', $admin);
        $this->permissions->denyAccess($deniedSub, $colaborador, $admin);
        $this->permissions->denyAccess($direccion, $colaborador, $admin);

        $this->actingAs($admin)->postJson(route('documents.store', $leyFolder), [
            'file' => UploadedFile::fake()->create('Archivo_Ley.pdf', 10, 'application/pdf'),
        ])->assertCreated();
        $this->actingAs($admin)->postJson(route('documents.store', $suspelFolder), [
            'file' => UploadedFile::fake()->create('Hoja_SUSPEL.pdf', 10, 'application/pdf'),
        ])->assertCreated();
        $this->actingAs($admin)->postJson(route('documents.store', $deniedSub), [
            'file' => UploadedFile::fake()->create('Reporte_Privado.pdf', 10, 'application/pdf'),
        ])->assertCreated();
        $this->actingAs($admin)->postJson(route('documents.store', $contratosOps), [
            'file' => UploadedFile::fake()->create('Contrato_Ops.pdf', 10, 'application/pdf'),
        ])->assertCreated();
        $this->actingAs($admin)->postJson(route('documents.store', $actasDir), [
            'file' => UploadedFile::fake()->create('Acta_Dir.pdf', 10, 'application/pdf'),
        ])->assertCreated();

        // 1. Explorador raíz: sin barra de pestañas, muestra conteos acumulados multinivel excluyendo DENY.
        $indexRes = $this->actingAs($colaborador)->get(route('folders.index'))->assertOk();
        $indexRes->assertDontSee('sdr-area-tabs', false)
            ->assertSee('Seguridad')
            ->assertSee('3 subcarpetas')
            ->assertSee('2 archivos')
            ->assertSee('Operaciones')
            ->assertSee('1 subcarpeta')
            ->assertSee('1 archivo')
            ->assertDontSee('Dirección Confidencial')
            ->assertDontSee('Incidencias Privadas');

        // 2. Buscador (/documents/search?area=...): barra scrollable horizontal, cascada de subcarpetas y badge de Área.
        $areaSearch = $this->actingAs($colaborador)
            ->get('/documents/search?area='.$seguridad->id)
            ->assertOk();

        $areaSearch->assertSee('sdr-area-tabs flex-nowrap overflow-x-auto', false)
            ->assertSee('Todas')
            ->assertSee('Archivo_Ley.pdf')
            ->assertSee('Hoja_SUSPEL.pdf')
            ->assertSee('Seguridad / Reglamentos / SUSPEL')
            ->assertDontSee('Contrato_Ops.pdf')
            ->assertDontSee('Contratos Operativos')
            ->assertDontSee('Reporte_Privado.pdf')
            ->assertDontSee('Dirección Confidencial')
            ->assertDontSee('Acta_Dir.pdf');

        // 3. folder_id contradictorio de otra área se limpia automáticamente cuando se selecciona un área válida.
        $contradictory = $this->actingAs($colaborador)
            ->get(route('documents.search', [
                'area' => $seguridad->id,
                'folder_id' => $contratosOps->id,
            ]))
            ->assertOk();

        $contradictory->assertViewHas('filters', fn (array $f): bool => $f['area'] === $seguridad->id && $f['folder_id'] === null)
            ->assertSee('Archivo_Ley.pdf')
            ->assertDontSee('Contrato_Ops.pdf');

        // 4. Área denegada por DENY o carpeta no-raíz en parámetro area no filtran datos.
        $this->actingAs($colaborador)
            ->get(route('documents.search', ['area' => $direccion->id]))
            ->assertOk()
            ->assertDontSee('Acta_Dir.pdf')
            ->assertDontSee('Archivo_Ley.pdf');

        $this->actingAs($colaborador)
            ->get(route('documents.search', ['area' => $reglamentos->id]))
            ->assertOk()
            ->assertDontSee('Archivo_Ley.pdf');

        // 5. Selector rápido de área en breadcrumb de folders.show al navegar en subcarpeta profunda.
        $this->actingAs($colaborador)
            ->get(route('folders.show', $leyFolder))
            ->assertOk()
            ->assertSee('<a href="'.route('folders.index').'">Explorador</a>', false)
            ->assertSee('sdr-area-switcher', false)
            ->assertSee('Área: Seguridad')
            ->assertSee('Área: Operaciones')
            ->assertDontSee('Área: Dirección Confidencial');
    }

    public function test_mime_spoofed_inline_preview_forces_safe_content_type_and_csp(): void
    {
        Storage::fake('local');

        $admin = $this->createUserWithRole('Administrador');
        $folder = Folder::create(['name' => 'Seguridad Preview']);

        $fakeTxtHtml = UploadedFile::fake()->createWithContent('payload.txt', '<html><script>alert(1)</script></html>');
        $this->actingAs($admin)->postJson(route('documents.store', $folder), ['file' => $fakeTxtHtml])->assertCreated();
        $txtDoc = Document::where('name', 'payload.txt')->firstOrFail();
        $txtDoc->currentVersion->forceFill(['mime_type' => 'text/html; charset=utf-8'])->save();

        $txtRes = $this->actingAs($admin)->get(route('documents.preview', $txtDoc))->assertOk();
        $this->assertSame('text/plain; charset=UTF-8', $txtRes->headers->get('Content-Type'));
        $this->assertSame('nosniff', $txtRes->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString("default-src 'none'", (string) $txtRes->headers->get('Content-Security-Policy'));

        $fakePdfHtml = UploadedFile::fake()->createWithContent('trampa.pdf', '<html><body>xss</body></html>');
        $this->actingAs($admin)->postJson(route('documents.store', $folder), ['file' => $fakePdfHtml])->assertCreated();
        $pdfDoc = Document::where('name', 'trampa.pdf')->firstOrFail();
        $pdfDoc->currentVersion->forceFill(['mime_type' => 'text/html'])->save();

        $pdfRes = $this->actingAs($admin)->get(route('documents.preview', $pdfDoc))->assertOk();
        $this->assertSame('application/pdf', $pdfRes->headers->get('Content-Type'));
        $this->assertSame('SAMEORIGIN', $pdfRes->headers->get('X-Frame-Options'));
        $this->assertSame("frame-ancestors 'self'", $pdfRes->headers->get('Content-Security-Policy'));
    }

    public function test_explorer_show_renders_partial_auto_sync_targets_and_updates_counts_on_ajax_fetch(): void
    {
        Storage::fake('local');

        $admin = $this->createUserWithRole('Administrador');
        $folder = Folder::create(['name' => 'Sincronizacion Automatica', 'created_by' => $admin->id]);

        // Estado inicial (0 documentos): targets listos, sin enlace manual "Actualizar lista" ni badge de árbol aún.
        $initial = $this->actingAs($admin)
            ->get(route('folders.show', $folder))
            ->assertOk()
            ->assertSee('id="sdr-kpi-documents-count"', false)
            ->assertSee('id="sdr-folder-contents-card"', false)
            ->assertSee('data-folder-id="'.$folder->id.'"', false)
            ->assertSee('syncFolderView()', false)
            ->assertSee("window.addEventListener('online'", false)
            ->assertSee('Lista actualizada automáticamente')
            ->assertSee('Reintentar sincronización')
            ->assertDontSee('Actualizar lista')
            ->assertSee('Ubicación vacía');

        $this->assertStringNotContainsString('title="1 archivos activos"', $initial->getContent());

        // Subir 2 archivos (simulando tanda de cola concurrente).
        $this->actingAs($admin)->postJson(route('documents.store', $folder), [
            'file' => UploadedFile::fake()->create('Procedimiento_01.pdf', 15, 'application/pdf'),
        ])->assertCreated();
        $this->actingAs($admin)->postJson(route('documents.store', $folder), [
            'file' => UploadedFile::fake()->create('Registro_02.docx', 15, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
        ])->assertCreated();

        // Fetch XHR silencioso usado por syncFolderView() devuelve KPI, tabla y contador lateral actualizados.
        $this->actingAs($admin)
            ->get(route('folders.show', $folder), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertSee('2 documentos')
            ->assertSee('title="2 archivos activos"', false)
            ->assertSee('Procedimiento_01.pdf')
            ->assertSee('Registro_02.docx')
            ->assertSee('js-sdr-preview-trigger', false);
    }

    public function test_explorer_sync_indicators_are_mutually_exclusive_and_free_of_css_conflicts(): void
    {
        Storage::fake('local');

        $admin = $this->createUserWithRole('Administrador');
        $folder = Folder::create(['name' => 'Indicadores Sincronizacion', 'created_by' => $admin->id]);

        $content = $this->actingAs($admin)
            ->get(route('folders.show', $folder))
            ->assertOk()
            ->getContent();

        // Un unico estado visual derivado de isSyncing / pendingSync / syncStatus.
        $this->assertStringContainsString('get syncIndicator()', $content);

        foreach (['syncing', 'synced', 'failed'] as $state) {
            $this->assertStringContainsString('x-show="syncIndicator === \''.$state.'\'"', $content);

            // El envoltorio toggled por x-show no debe llevar utilidades display con
            // !important (Bootstrap las fuerza y anularia el display:none de Alpine)
            // ni display inline (Alpine lo elimina con removeProperty al re-mostrar).
            preg_match('/<span[^>]*x-show="syncIndicator === \''.$state.'\'"[^>]*>/i', $content, $matches);

            $this->assertNotEmpty($matches, 'No se encontro el contenedor x-show para el estado '.$state.'.');
            $this->assertStringNotContainsString('d-flex', $matches[0]);
            $this->assertStringNotContainsString('d-inline', $matches[0]);
            $this->assertStringNotContainsString('display:', $matches[0]);
        }

        // Las condiciones antiguas y redundantes ya no existen en el marcado.
        $this->assertStringNotContainsString('x-show="isSyncing"', $content);
        $this->assertStringNotContainsString('x-show="pendingSync && !isSyncing"', $content);

        // El layout flexible vive en el hijo interno del envoltorio controlado por x-show.
        $this->assertStringContainsString(
            '<span class="small d-inline-flex align-items-center gap-1" style="color: var(--ta-text-muted);">',
            $content
        );

        // Cada estado se renderiza una sola vez (sin duplicar indicadores).
        $this->assertSame(1, substr_count($content, 'Sincronizando lista...'));
        $this->assertSame(1, substr_count($content, 'Lista actualizada automáticamente'));
        $this->assertSame(1, substr_count($content, 'Reintentar sincronización'));
    }
}
