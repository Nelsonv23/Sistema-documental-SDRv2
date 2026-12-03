<?php

namespace App\Console\Commands;

use App\Models\Folder;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\DocumentStorageService;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class ResetSgiStructureCommand extends Command
{
    protected $signature = 'sdr:reset-sgi-structure {--force : Confirmar el borrado permanente de carpetas y documentos existentes}';

    protected $description = 'Limpia el repositorio documental actual (conservando usuarios, roles y auditoría) e inicializa la jerarquía oficial SGI de 13 áreas';

    /**
     * Jerarquía oficial SGI: 13 macro-áreas raíz con sus subcarpetas multinivel.
     *
     * @var array<string, array<int|string, mixed>>
     */
    public const SGI_HIERARCHY = [
        'Políticas SDR' => [
            'Políticas SGI' => [
                'Registros de Difusión',
                'Leyes y Reglamentos',
            ],
            'Políticas RRLL' => [
                'Registros de Difusión',
                'Leyes y Reglamentos',
            ],
            'Políticas SST' => [
                'Registros de Difusión',
                'Leyes y Reglamentos',
            ],
            'Políticas de Ambiente' => [
                'Registros de Difusión',
                'Leyes y Reglamentos',
            ],
        ],
        'Gestión de NO Conformidades' => [
            'Control de Registros',
            'Listados de Orden General LOG',
            'Estatus de las NO Conformidades',
        ],
        'Planificación Estratégica' => [
            'Misión y Visión',
            'Objetivos del SGI',
            'Revisiones Gerenciales del SGI',
            'Reuniones PHVA (Plan-Hacer-Verificar-Actuar)',
            'Certificaciones (ISO 9001, ISO 14001, ISO 45001, ISO 50001)',
            'Acreditaciones (SICEP, MOP, RENNEGOCIOS)',
        ],
        'Sistema Gestión Calidad' => [
            'Gestión de las Auditorías' => [
                'Auditorías Internas',
                'Auditorías Externas',
                'Planes y Programas',
                'Registros Evidencia',
            ],
            'Percepción de los Clientes' => [
                'Satisfacción de Clientes',
                'Encuestas y Evaluaciones',
                'Felicitaciones y Quejas',
            ],
            'Mejora Continua SGI' => [
                'Gestión de Calidad Proyectos',
                'Gestión de Calidad Procesos de Apoyo',
            ],
            'Programa Capacitación Registros' => [
                'Capacitación Interna',
                'Capacitación Externa',
            ],
            'Gestión de Redes y Comunicaciones',
        ],
        'Manual de los Documentos SGI' => [
            'Manual de Documentos LOG',
            'Procedimientos Operacionales',
            'Procedimientos de Gestión',
        ],
        'Relaciones Laborales RRLL' => [
            'Procedimientos Específicos',
            'Información de los Contratos',
            'Gestión de Proyectos',
            'Gestión Otros Procesos',
        ],
        'Sistema de Gestión de SST' => [
            '1.- Plan de SST',
            '2.- Programa de SST',
            '3.- RIOHS 2026',
            '4.- Cumplimiento Legal Seguridad' => [
                '1.- Plan de Seguridad',
                '2.- Estudio Necesidades EPPs',
                '3.- Programa de Capacitaciones',
                '4.- Cumplimiento Ley 16.744',
                '5.- Cumplimiento Ley Karin 21.643',
                '6.- Cumplimiento DS 594',
                '7.- Información Riesgos Laborales',
                '8.- Procedimientos de Trabajo Seguro',
                '9.- Matriz de Riesgos',
                '10.- Plan de Emergencia',
                '11.- Herramientas de Control del Riesgo',
                '12.- Gestión de Accidentes',
                '13.- Inspecciones de Seguridad',
            ],
            '5.- Cumplimiento Legal Salud' => [
                '1.- Plan de Salud Laboral',
                '2.- Exámenes Pre y Ocupacionales',
                '3.- Protocolos Ministeriales',
                '4.- HDS SUSPEL',
                '5.- Control Interno de Salud',
            ],
            '6.- Estadísticas de SST',
            '7.- Creación de Sucursales y Obras',
            '8.- Comité Paritario',
            '9.- Auditorías',
            '10.- Reconocimiento',
            '11.- Gestión Control Personal',
            '12.- Gestión Control de Compras y Adquisición',
            '13.- Registros Reuniones de SST y MA',
        ],
        'Contratos / Proyectos' => [
            'Zona Norte' => [
                'Información del Contrato',
                'Oficina Técnica',
                'Procedimientos Específicos',
                'Registros',
            ],
            'Zona Sur' => [
                'Información del Contrato',
                'Oficina Técnica',
                'Procedimientos Específicos',
                'Registros',
            ],
        ],
        'Maquinarias y Equipos M&E' => [
            'Documentación de Equipos',
            'Kit de Mantención por Equipos',
        ],
        'Logística Abastecimiento' => [
            'Procedimientos Específicos',
        ],
        'Estudio de Propuestas' => [
            'Estudio de Proyectos',
            'Proyectos Adjudicados',
            'Estatus SDR',
        ],
        'Finanzas' => [
            'Pago de Sueldos',
            'Rendiciones Cajas Chicas',
            'Estatus Pago Equipos Leasing',
        ],
        'Sistema Gestión Ambiental' => [
            '1.- Plan de MA',
            '2.- Programa de MA',
            '3.- Listado de SUSPEL',
            '4.- Inventario SUSPEL',
            '5.- Cumplimiento Legal',
            '6.- Herramientas de Control del Riesgo',
            '7.- Señalética de Seguridad',
        ],
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly NotificationService $notifications,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        if (! $this->option('force')) {
            if (! $this->input->isInteractive() || ! $this->confirm(
                'Esta operación eliminará permanentemente todas las carpetas, documentos, versiones y comentarios existentes (conservando usuarios, roles y auditoría). ¿Deseas continuar?',
                false
            )) {
                $this->warn('Operación cancelada. Ejecuta con --force para confirmar el reinicio de la estructura SGI.');

                return self::FAILURE;
            }
        }

        $deletedFilesCount = $this->cleanPrivateDocumentsDisk();
        $adminCreator = $this->resolveAdminCreator();
        $inOuterTransaction = DB::transactionLevel() > 0;
        $tablesToClear = ['comments', 'document_versions', 'documents', 'folder_permissions', 'folders'];

        $clearTables = function () use ($tablesToClear): void {
            Schema::disableForeignKeyConstraints();
            try {
                $this->notifications->deleteDocumentLinkedNotifications();

                foreach ($tablesToClear as $table) {
                    DB::table($table)->delete();
                }
            } finally {
                Schema::enableForeignKeyConstraints();
            }
        };

        if (! $inOuterTransaction) {
            DB::transaction($clearTables);

            // Ejecutar DDL de reinicio de AUTO_INCREMENT fuera de toda transacción activa para evitar commits implícitos en MySQL/MariaDB.
            if (DB::transactionLevel() === 0 && in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                foreach ($tablesToClear as $table) {
                    DB::statement("ALTER TABLE `{$table}` AUTO_INCREMENT = 1");
                }
            }
        }

        $createdCount = DB::transaction(function () use ($clearTables, $inOuterTransaction, $adminCreator, $deletedFilesCount): int {
            if ($inOuterTransaction) {
                $clearTables();
            }

            $totalCreated = 0;
            foreach (self::SGI_HIERARCHY as $rootName => $children) {
                $totalCreated += $this->createFolderBranch($rootName, $children, null, $adminCreator?->id);
            }

            $this->audit->log('system.structure_reset', null, [
                'root_areas' => count(self::SGI_HIERARCHY),
                'folders_created' => $totalCreated,
                'deleted_files' => $deletedFilesCount,
            ], $adminCreator);

            return $totalCreated;
        });

        $this->info("Estructura SGI reinicializada correctamente: {$createdCount} carpetas creadas en ".count(self::SGI_HIERARCHY)." áreas raíz (archivos eliminados de disco: {$deletedFilesCount}).");

        return self::SUCCESS;
    }

    private function cleanPrivateDocumentsDisk(): int
    {
        if (! extension_loaded('fileinfo') && ! app()->runningUnitTests()) {
            $diskRoot = (string) config('filesystems.disks.'.DocumentStorageService::DISK.'.root', storage_path('app/private'));
            $documentsPath = rtrim($diskRoot, '/\\').DIRECTORY_SEPARATOR.DocumentStorageService::DIRECTORY;
        } else {
            $documentsPath = Storage::disk(DocumentStorageService::DISK)
                ->path(DocumentStorageService::DIRECTORY);
        }

        if (! File::exists($documentsPath) || ! File::isDirectory($documentsPath)) {
            return 0;
        }

        $deletedCount = count(File::allFiles($documentsPath));
        File::cleanDirectory($documentsPath);

        return $deletedCount;
    }

    private function resolveAdminCreator(): ?User
    {
        return User::query()
            ->active()
            ->role('Administrador')
            ->orderBy('id')
            ->first()
            ?? User::query()->active()->orderBy('id')->first();
    }

    /**
     * @param  array<int|string, mixed>  $children
     */
    private function createFolderBranch(string $name, array $children, ?int $parentId, ?int $creatorId): int
    {
        $folder = Folder::create([
            'parent_id' => $parentId,
            'name' => $name,
            'created_by' => $creatorId,
        ]);

        $count = 1;

        foreach ($children as $key => $value) {
            if (is_array($value)) {
                $count += $this->createFolderBranch((string) $key, $value, (int) $folder->id, $creatorId);
            } else {
                $count += $this->createFolderBranch((string) $value, [], (int) $folder->id, $creatorId);
            }
        }

        return $count;
    }
}
