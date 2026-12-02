<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Folder;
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

    public function test_explorer_index_displays_personalized_welcome_and_role_specific_kpis(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['name' => 'Ana Administradora', 'is_active' => true]);
        $admin->syncRoles(['Administrador']);

        $colaborador = User::factory()->create(['name' => 'Luis Colaborador', 'is_active' => true]);
        $colaborador->syncRoles(['Colaborador']);

        $rootAllowed = Folder::create(['name' => 'General', 'created_by' => $admin->id]);
        $subDenied = Folder::create(['name' => 'Privada', 'parent_id' => $rootAllowed->id, 'created_by' => $admin->id]);
        $this->permissions->grantAccess($rootAllowed, 'Colaborador', $admin);
        $this->permissions->denyAccess($subDenied, $colaborador, $admin);

        // Subida propia en carpeta permitida + subida de Admin en carpeta permitida + subida en carpeta denegada + archivo en papelera.
        $own = $this->actingAs($colaborador)->postJson(route('documents.store', $rootAllowed), [
            'file' => UploadedFile::fake()->createWithContent('Propio.pdf', str_repeat('a', 2048)),
        ])->assertCreated();
        $other = $this->actingAs($admin)->postJson(route('documents.store', $rootAllowed), [
            'file' => UploadedFile::fake()->createWithContent('Equipo.pdf', str_repeat('b', 2048)),
        ])->assertCreated();
        $denied = $this->actingAs($admin)->postJson(route('documents.store', $subDenied), [
            'file' => UploadedFile::fake()->createWithContent('Secreto.pdf', str_repeat('c', 2048)),
        ])->assertCreated();

        // Documento antiguo (> 7 días) para probar el filtro de Novedades (7 días).
        $oldDoc = Document::findOrFail($other->json('id'));
        Document::withoutTimestamps(function () use ($oldDoc): void {
            $oldDoc->forceFill([
                'created_at' => now()->subDays(12),
                'updated_at' => now()->subDays(12),
            ])->saveQuietly();
        });

        // Documento en papelera para probar "En Papelera" en Administrador.
        $trashed = $this->actingAs($admin)->postJson(route('documents.store', $rootAllowed), [
            'file' => UploadedFile::fake()->createWithContent('Papelera.pdf', str_repeat('d', 1024)),
        ])->assertCreated();
        $this->actingAs($admin)->delete(route('documents.destroy', $trashed->json('id')))->assertRedirect();

        // Vista Administrador: saludo, rol, 4 KPIs (incluye Papelera + Almacenamiento + botón Nueva carpeta).
        $this->actingAs($admin)
            ->get(route('folders.index'))
            ->assertOk()
            ->assertSee('Bienvenido/a, Ana Administradora')
            ->assertSee('Administrador')
            ->assertSee('Carpetas disponibles')
            ->assertSee('Documentos activos')
            ->assertSee('Novedades (7 días)')
            ->assertSee('En Papelera')
            ->assertSee(route('admin.trash.index'))
            ->assertSee('Almacenamiento: 6.00 KB')
            ->assertSee('Nueva carpeta')
            ->assertViewHas('accessibleFoldersCount', 2)
            ->assertViewHas('rootFoldersCount', 1)
            ->assertViewHas('accessibleDocumentsCount', 3)
            ->assertViewHas('recentDocumentsCount', 2)
            ->assertViewHas('trashedDocumentsCount', 1);

        // Vista Colaborador: saludo, rol, KPIs respetando DENY, Mis documentos y sin botón Nueva carpeta.
        $this->actingAs($colaborador)
            ->get(route('folders.index'))
            ->assertOk()
            ->assertSee('Bienvenido/a, Luis Colaborador')
            ->assertSee('Colaborador')
            ->assertSee('Mis documentos')
            ->assertSee('En tus carpetas autorizadas')
            ->assertDontSee('En Papelera')
            ->assertDontSee('Nueva carpeta')
            ->assertViewHas('accessibleFoldersCount', 1)
            ->assertViewHas('rootFoldersCount', 1)
            ->assertViewHas('accessibleDocumentsCount', 2)
            ->assertViewHas('recentDocumentsCount', 1)
            ->assertViewHas('myDocumentsCount', 1);

        $this->assertNotNull($own->json('id'));
        $this->assertNotNull($denied->json('id'));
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

        // En index (raíz): Admin ve el árbol, el filtro, ubicación Raíz y 2 subcarpetas en SGI.
        $this->actingAs($admin)
            ->get(route('folders.index'))
            ->assertOk()
            ->assertSee('Estructura de carpetas')
            ->assertSee('Filtrar carpeta...')
            ->assertSee('Ubicación:</span> Raíz', false)
            ->assertSee('2 subcarpetas')
            ->assertSee('0 archivos');

        // Colaborador en index ve solo 1 subcarpeta accesible bajo SGI (excluye Auditoria Interna con DENY).
        $this->actingAs($colaborador)
            ->get(route('folders.index'))
            ->assertOk()
            ->assertSee('1 subcarpeta')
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

        // PDF, TXT e imagen sirven inline con nosniff y registran document.viewed.
        $pdfRes = $this->actingAs($colaborador)->get(route('documents.preview', $pdfDoc))->assertOk();
        $this->assertStringContainsString('inline', (string) $pdfRes->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $pdfRes->headers->get('X-Content-Type-Options'));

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

        // Detalle (documents.show): PDF con iframe sandbox, DOCX con Mammoth, PPTX con JSZip local, XLSX/PPT con aviso de descarga.
        $this->actingAs($admin)->get(route('documents.show', $pdfDoc))
            ->assertOk()
            ->assertSee('Vista previa del documento')
            ->assertSee('<iframe sandbox="allow-same-origin allow-scripts"', false)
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
}
