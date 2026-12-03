# SDR v2 — Estado Actual del Proyecto

> **Documento vivo de seguimiento diario.** Última actualización: 2026-12-02 (commit base en `main`: `5793e64`, con cambios locales hasta Commit 6).
> Complementa las reglas arquitectónicas cerradas definidas en [CLAUDE.md](CLAUDE.md) y `.agent/rules/contexto_sdr.md`.

---

## 1. Arquitectura y decisiones cerradas

- **Backend y runtime:** Laravel 13, PHP 8.4 (local Laragon PHP 8.4.25 NTS vía FastCGI con Apache 2.4.54) y MySQL 8.0 (local MySQL 8.0.30).
- **Autenticación y autorización:**
  - Laravel Fortify para inicio de sesión, recuperación y restablecimiento de contraseña, deshabilitando el registro público (`registration` desactivado) y con validación de usuario activo (`EnsureUserIsActive`).
  - Spatie Permission para roles base (`Administrador`, `Jefatura`, `Colaborador`).
- **Frontend e interfaz:**
  - Blade + Bootstrap 5.3 + recursos base Purple (`public/assets/purple/`) + hoja de estilos corporativa `public/css/tailadmin-sdr.css` (estilo TailAdmin/Orchid con tokens `--sdr-surface-bg`, `--sdr-border-color`, `--sdr-card-shadow`, modo claro y modo oscuro) + Alpine.js + Lucide Icons.
  - *Nota técnica:* Aunque inicialmente se evaluó AdminLTE v3.15.3 en la especificación original, la aplicación en disco opera sin AdminLTE ni compilación Vite requerida en producción, utilizando exclusivamente los activos estáticos mencionados en `public/`.
  - Identidad visual adaptativa claro/oscuro en sidebar/login (`logo-version-azul.png` / `logo-sdr-blanco.png`), campana de notificaciones con badge rojo de alto contraste (`.sdr-notif-badge`) y footer institucional con enlace a LA TRIADA.
- **Almacenamiento privado y descarga segura:**
  - Archivos almacenados fuera del directorio público en el disco privado (`storage/app/private`), sin `public/storage` symlink.
  - Descarga, previsualización inline y avatares servidos exclusivamente mediante rutas y controladores autenticados tras validar políticas y permisos.
- **Control de acceso documental (herencia y `DENY` absoluto):**
  - Evaluado en `FolderPermissionService` (`canAccess`, permisos heredados por jerarquía de carpetas).
  - Precedencia **DENY absoluto**: si un usuario o su rol tiene denegación (`DENY`), el bloqueo prevalece sobre cualquier permiso heredado o superior y oculta completamente carpetas, documentos, resultados de búsqueda y notificaciones asociadas.
- **Subida asíncrona de documentos:**
  - Cola de subida gestionada en cliente (Alpine.js) con un máximo de **2 archivos concurrentes**, progreso por archivo y soporte de versionado (`DocumentVersion`).
- **Auditoría inmutable y notificaciones:**
  - Registro de acciones en `audit_logs` mediante `AuditLogger` (histórico no editable desde la aplicación, con comando de archivado/limpieza programable).
  - Bandeja interna en `notifications` con polling ligero en el layout principal y notificaciones al comentar documentos enviadas únicamente a usuarios activos con acceso efectivo (`FolderPermissionService::canAccess`), respetando el bloqueo `DENY`.

---

## 2. Entornos operativos

| Entorno | URL | Ruta en servidor / local | Base de datos / Estado |
| :--- | :--- | :--- | :--- |
| **Local** | `http://sdr-v2.test` | `C:\Users\NELSON\Desktop\laragon\www\sdr-v2` | MySQL 8.0.30 local · Rama `main` sincronizada con `origin/main` en `5793e64` |
| **Staging / Pruebas** | `https://pruebas.sdrservicios.cl` | `~/sdr-v2-staging` | `qkncwrsb_pruebas_sdr_db2026` · Migrado, con seeders y operativo para validación de usuarios |
| **Producción** | `https://intranet.sdrservicios.cl` | `~/sdr-v2` | Pendiente de despliegue tras validación final en staging |

---

## 3. Implementación verificada en el repositorio

### Modelos (`app/Models/`)
- `User`, `Folder`, `FolderPermission`, `Document`, `DocumentVersion`, `Comment`, `Notification`, `AuditLog` (incluye catálogo centralizado `ACTION_CATALOG` y presenters `actionLabel()` / `actionBadgeClass()` / `labelFor()` / `groupFor()`).

### Migraciones y Seeders (`database/`)
- **Migraciones:** tablas base (`users`, `cache`, `jobs`), `create_permission_tables`, `add_sdr_columns_to_users_table`, `add_soft_deletes_to_users_table`, `create_folders_table`, `create_folder_permissions_table`, `create_documents_table`, `create_document_versions_table`, `create_comments_table`, `create_notifications_table`, `create_audit_logs_table`.
- **Seeders:** `DatabaseSeeder`, `RolesAndPermissionsSeeder`, `UsersSeeder`.

### Controladores, Middleware, Políticas, Servicios y Comandos (`app/`)
- **Controladores (`app/Http/Controllers/`):**
  - `DashboardController` (`index` — Inicio `/dashboard` y `/`, KPIs por rol Administrador/Jefatura/Colaborador, cuota de hosting `hosting_quota_mb` con alertas `75%`/`90%`, distribución por formato con paleta diferenciada y últimos 5 documentos autorizados con acceso rápido a vista previa)
  - `FolderController` (`index`, `show`, `store`, `update`, `destroy`, `permissions`, `storePermission`, `destroyPermission`, `buildAccessibleTree`, `buildBreadcrumbs` — Explorador documental de dos paneles SGI en `/folders` y `/explorer` sin KPI cards superiores)
  - `DocumentController` (`show` con redirección informativa ante documentos eliminados/inexistentes sin 404 y `destroy` con limpieza de notificaciones vinculadas), `CommentController`, `NotificationController` (`unreadCount`, `index`, `open` seguro ante 404, `markRead`, `destroy`), `ProfileController` (incluye cálculo de áreas raíz autorizadas con `DENY` absoluto y matriz de privilegios efectivos del rol en `edit`), `SearchController`
  - `Admin\AdminUserController` (incluye baja segura `destroy` con `SoftDeletes`, salvaguardas `403` de cuenta maestra/sesión activa/último admin activo, limpieza de permisos/notificaciones/tokens/sesiones, liberación de email único y auditoría inmutable), `Admin\TrashController`, `Admin\AuditLogController`
- **Middleware (`app/Http/Middleware/`):** `EnsureUserIsActive` (expulsa cuentas desactivadas o eliminadas con `SoftDeletes`)
- **Servicios (`app/Services/`):** `FolderPermissionService` (herencia, `DENY` absoluto y agregación en memoria `authorizedAreaSummary()` por áreas raíz sin N+1), `DocumentStorageService` (almacenamiento privado, clasificación de formatos previsualizables `pdf`/`img`/`txt`/`docx`/`pptx`, streaming `inline` UTF-8 con `nosniff`), `DocumentSearchService` (búsqueda híbrida FULLTEXT + `LIKE` parametrizado parcial e insensible a mayúsculas/minúsculas sobre `utf8mb4_unicode_ci` con escape de comodines `%`/`_`, filtro en cascada por `area` raíz y filtrado estricto por carpetas autorizadas/DENY), `NotificationService` (limpieza de notificaciones al eliminar/purgar documentos o reiniciar SGI, verificación por lote sin N+1 de disponibilidad documental y resolución segura sin 404), `AuditLogger`
- **Políticas y Observer:** `FolderPolicy`, `DocumentPolicy`, `FolderObserver`
- **Comandos Artisan (`app/Console/Commands/`):** `PurgeTrashedDocuments`, `CleanOrphanDocuments`, `ArchiveOldAuditLogs`, `ResetSgiStructureCommand` (`sdr:reset-sgi-structure --force`, limpia repositorio documental y disco privado `documents/` mediante `File::cleanDirectory` sin depender de `fileinfo` en CLI, conservando `avatars/`/usuarios/roles/auditoría e inicializando las 13 macro-áreas SGI con 114 carpetas multinivel y `path` materializado vía `FolderObserver`)

### Vistas Blade (`resources/views/`)
- **Layouts y parciales:** `layouts/app.blade.php`, `layouts/guest.blade.php` (incluye Bootstrap 5.3, Lucide Icons y Alpine.js), `partials/sidebar.blade.php`, `partials/navbar.blade.php`, `partials/footer.blade.php`, `partials/user-status-tag.blade.php` (`(Usuario eliminado)` / `(Inactivo)`), `partials/document-preview-modal.blade.php`, `partials/document-preview-button.blade.php`, `partials/docx-renderer-script.blade.php`, `partials/pptx-renderer-script.blade.php` (visor privado multi-formato: `<iframe>` en mismo origen sin `sandbox` + respaldo `#sdrPreviewPdfDirectLink` para `.pdf`, `<iframe sandbox>` para `.txt`, `<img>` para imágenes, `mammoth.browser.min.js` en cliente para `.docx`, `public/vendor/jszip/jszip.min.js` local en cliente para `.pptx` con tarjetas por diapositiva/imágenes Blob liberadas al cerrar, y descarga directa para `.ppt`/`.xlsx`/`.xls`/`.zip`)
- **Autenticación:** `auth/login.blade.php` (con botón mostrar/ocultar contraseña en Alpine.js + Lucide `eye`/`eye-off`, manteniendo intacta la lógica de Fortify), `auth/forgot-password.blade.php`, `auth/reset-password.blade.php`
- **Explorador documental SGI, Dashboard y documentos:**
  - `dashboard/index.blade.php` (Inicio ejecutivo por rol, barra de ocupación de hosting, gráfico SVG/CSS por formato y recientes autorizados)
  - `folders/index.blade.php`, `folders/show.blade.php`, `folders/permissions.blade.php`
  - `folders/partials/tree-panel.blade.php`, `folders/partials/tree-node.blade.php` (indicador de expansión con botón `24×24px`, ícono Lucide `chevron-right` `17px` `stroke-width: 2.25` en `#0049A4` con rotación suave `90deg` al expandir y espaciador alineado de `24×24px` para nodos hoja, estilos en `public/css/tailadmin-sdr.css`)
  - `documents/show.blade.php`, `documents/search.blade.php`
- **Notificaciones y Perfil:** `notifications/index.blade.php`, `profile/edit.blade.php` (layout simétrico de 2 niveles en `public/css/tailadmin-sdr.css`: Nivel 1 Identidad/Seguridad nivelado en altura con Foto de perfil; Nivel 2 de ancho completo "Áreas Autorizadas y Permisos Efectivos" con grid 2 columnas de áreas SGI habilitadas + `Ver todas las áreas (+N)` en Alpine.js y lista vertical de 5 `Privilegios Operativos`)
- **Administración:** `admin/users/{index,create,edit}.blade.php`, `admin/trash/index.blade.php`, `admin/audit-logs/index.blade.php` (badges semánticos con etiquetas empresariales en español + tooltip técnico y filtro **Acción** agrupado por categoría)

### Pruebas automatizadas (`tests/`)
- `tests/Feature/`: `AuthTest.php`, `AdminUsersTest.php`, `FolderPermissionTest.php`, `DocumentExplorerTest.php`, `AuditTrashCommentsNotificationsTest.php`, `ProfileTest.php`, `SecurityAuditTest.php`, `ResetSgiStructureTest.php`, `ExampleTest.php`
- `tests/Unit/`: `ExampleTest.php`

### Últimos commits en `main` (`origin/main`)
- `5793e64` — Actualizar explorador documental con arbol jerarquico de carpetas (explorador de dos paneles SGI)
- `1d85d34` — Actualizar textos del footer institucional y enlace a LA TRIADA
- `3c119f4` — Eliminar redundancia de textos en tarjeta de foto de perfil
- `33035f6` — Alinear posicion y dimensiones exactas del logotipo entre modo claro y oscuro
- `cd11758` — Eliminar redundancia de textos y optimizar vista de notificaciones

---

## 4. Siguientes pasos pendientes (en orden exacto)

> **Nota sobre el Explorador documental SGI de dos paneles:** ya fue implementado localmente y subido a `origin/main` en el commit `5793e64`.

1. **Registrar los commits locales y subir a `origin/main`:**
   - Primer commit (`Feat(auth): agregar boton para mostrar u ocultar contrasena en login`): `resources/views/auth/login.blade.php`, `resources/views/layouts/guest.blade.php` y actualización en `SDR_PROYECTO_ESTADO_ACTUAL.md`.
   - Segundo commit (`Feat(search): habilitar coincidencia parcial insensible a mayusculas en buscador`): `app/Services/DocumentSearchService.php`, `tests/Feature/DocumentExplorerTest.php` y actualización en `SDR_PROYECTO_ESTADO_ACTUAL.md`.
   - Tercer commit (mejora visual en árbol del explorador): `resources/views/folders/partials/tree-node.blade.php`, `resources/views/folders/partials/tree-panel.blade.php`, `public/css/tailadmin-sdr.css` y actualización en `SDR_PROYECTO_ESTADO_ACTUAL.md`.
   - Cuarto commit (baja segura de usuarios con `SoftDeletes` e historial intacto): migración `add_soft_deletes_to_users_table`, `User` + relaciones históricas `withTrashed()` (`Document`, `DocumentVersion`, `Comment`, `Folder`, `FolderPermission`, `AuditLog`), `AdminUserController@destroy`, `EnsureUserIsActive`, `FortifyServiceProvider`, `AuditLogController`, `routes/web.php`, `resources/views/admin/users/index.blade.php`, `resources/views/partials/user-status-tag.blade.php`, vistas históricas (`documents/{show,search}`, `folders/show`, `admin/{trash,audit-logs}/index`), `tests/Feature/AdminUsersTest.php` y `SDR_PROYECTO_ESTADO_ACTUAL.md`.
   - Quinto commit (vista previa privada multi-formato en Explorador, Búsqueda y Detalle): `DocumentStorageService`, `DocumentController`, `public/css/tailadmin-sdr.css`, `resources/views/partials/{document-preview-modal,document-preview-button,docx-renderer-script}.blade.php`, `resources/views/folders/show.blade.php`, `resources/views/documents/{search,show}.blade.php`, `tests/Feature/DocumentExplorerTest.php` y `SDR_PROYECTO_ESTADO_ACTUAL.md`.
   - Sexto commit (vista previa privada de presentaciones `.pptx` en cliente con JSZip local): `public/vendor/jszip/jszip.min.js`, `DocumentStorageService`, `DocumentController`, `public/css/tailadmin-sdr.css`, `resources/views/partials/{pptx-renderer-script,document-preview-modal,document-preview-button}.blade.php`, `resources/views/documents/show.blade.php`, `tests/Feature/DocumentExplorerTest.php` y `SDR_PROYECTO_ESTADO_ACTUAL.md`.
   - Séptimo commit (catálogo legible en español y codificación semántica en Auditoría): `AuditLog` (`ACTION_CATALOG` y presenters), `AuditLogController` (filtro agrupado + CSV con descripción legible y código técnico), `resources/views/admin/audit-logs/index.blade.php`, `tests/Feature/AuditTrashCommentsNotificationsTest.php` y `SDR_PROYECTO_ESTADO_ACTUAL.md`.
   - Octavo commit (Dashboard ejecutivo Inicio vs Explorador limpio + cuota de hosting): `config/filesystems.php` (`hosting_quota_mb`), `.env.example`, `DashboardController`, `FolderController`, `routes/web.php`, `resources/views/partials/sidebar.blade.php`, `resources/views/dashboard/index.blade.php`, `resources/views/folders/index.blade.php`, `tests/Feature/{DocumentExplorerTest,ExampleTest}.php` y `SDR_PROYECTO_ESTADO_ACTUAL.md`.
   - Noveno commit (navegación y búsqueda por Áreas SGI con conteo acumulado multinivel): `FolderPermissionService`, `DocumentSearchService`, `SearchController`, `FolderController`, `routes/web.php` (`/documents/search`), `public/css/tailadmin-sdr.css`, `resources/views/documents/search.blade.php` (barra horizontal scrollable de áreas + select jerárquico + badge de área), `resources/views/folders/{index,show}.blade.php` (conteo acumulado en tabla + selector rápido de área en breadcrumb), `resources/views/folders/partials/tree-panel.blade.php` (auto-expansión y resaltado insensible a tildes), `tests/Feature/DocumentExplorerTest.php` y `SDR_PROYECTO_ESTADO_ACTUAL.md`.
   - Décimo commit (comando idempotente de inicialización SGI `sdr:reset-sgi-structure`): `app/Console/Commands/ResetSgiStructureCommand.php`, `app/Models/AuditLog.php` (`system.structure_reset`), `tests/Feature/ResetSgiStructureTest.php` y `SDR_PROYECTO_ESTADO_ACTUAL.md`.
   - Ajuste post-Commit 10 en `ResetSgiStructureCommand.php`: reemplazada limpieza Flysystem (`Storage::allFiles`/`deleteDirectory`) por `File::exists`/`File::allFiles`/`File::cleanDirectory` sobre `$disk->path('documents')` para compatibilidad con CLI cPanel sin `fileinfo`.
   - Undécimo commit (desbloqueo de vista previa PDF nativa en modal/detalle y paleta diferenciada por formato en Dashboard): `app/Http/Controllers/DocumentController.php` (`X-Frame-Options: SAMEORIGIN`, `Content-Security-Policy: frame-ancestors 'self'`, `Content-Disposition: inline` sin alterar `download`), `resources/views/partials/document-preview-modal.blade.php` y `resources/views/documents/show.blade.php` (eliminación de `sandbox` en iframe PDF + enlace directo de respaldo `#sdrPreviewPdfDirectLink`), `app/Http/Controllers/DashboardController.php` y `resources/views/dashboard/index.blade.php` (colores diferenciados por formato en "Distribución por formato": rojo PDF, azul Word, naranja PowerPoint, verde Excel, púrpura Imágenes, gris Otros; contadores enteros sin porcentaje textual junto a cada formato y badge `<n> documento(s)`), `tests/Feature/DocumentExplorerTest.php` y `SDR_PROYECTO_ESTADO_ACTUAL.md`.
   - Duodécimo commit (rediseño de 2 niveles en Mi Perfil con tarjeta de ancho completo "Áreas Autorizadas y Permisos Efectivos"): `app/Http/Controllers/ProfileController.php` (`edit()` con macro-áreas raíz filtradas por `FolderPermissionService` / `DENY` absoluto y `resolveRolePrivileges()` para los 5 privilegios operativos), `public/css/tailadmin-sdr.css` (`.sdr-profile-shell`, `.sdr-dropzone-compact`, `.sdr-governance-divider`, `.sdr-area-access-pill`, `.sdr-privilege-row` con soporte modo claro/oscuro), `resources/views/profile/edit.blade.php` (Nivel 1 nivelado en altura y Nivel 2 en 2 sub-bloques con expansión Alpine.js `Ver todas las áreas (+N)` / `Mostrar menos`), `tests/Feature/ProfileTest.php` y `SDR_PROYECTO_ESTADO_ACTUAL.md`.
   - Decimotercer commit (alineación al 100 % de ancho en Mi Perfil y prevención de errores 404 en notificaciones de documentos eliminados): `public/css/tailadmin-sdr.css` y `resources/views/profile/edit.blade.php` (`width: 100%` / `w-100` sin `max-width` para igualar bordes con el resto del sistema), `app/Services/NotificationService.php`, `app/Models/Document.php` (limpieza al eliminar/`forceDelete`), `app/Http/Controllers/DocumentController.php` (`destroy` limpia notificaciones y `show` redirige con flash informativo ante eliminados), `app/Console/Commands/ResetSgiStructureCommand.php` (limpia notificaciones vinculadas a documentos), `app/Http/Controllers/NotificationController.php` (`unreadCount`/`index`/`open` seguros + `destroy`), `routes/web.php` (`missing()` sin 404 + `notifications.destroy`), `resources/views/layouts/app.blade.php` (soporte flash `info`), `resources/views/partials/navbar.blade.php` y `resources/views/notifications/index.blade.php` (estado `Documento eliminado`, enlace `Abrir` deshabilitado y botones `Marcar leída`/`Eliminar`), `tests/Feature/{AuditTrashCommentsNotificationsTest,ResetSgiStructureTest,ProfileTest}.php` y `SDR_PROYECTO_ESTADO_ACTUAL.md`.
   - Subir la rama `main` a `origin/main` (incluyendo la documentación de seguimiento).
2. **Desplegar los últimos cambios en Staging (`https://pruebas.sdrservicios.cl`):**
   - En `~/sdr-v2-staging`, ejecutar `git pull origin main` seguido de `php artisan migrate --force && php artisan view:clear && php artisan config:clear && php artisan route:clear`.
3. **Validación funcional con usuarios en Staging:**
   - Probar en `https://pruebas.sdrservicios.cl`: explorador jerárquico SGI de dos paneles, creación/navegación de subcarpetas, subida concurrente de documentos, permisos con `DENY` absoluto, comentarios y campana/bandeja de notificaciones, modo claro/oscuro y perfil de usuario.
4. **Paso a Producción (`https://intranet.sdrservicios.cl`):**
   - Una vez aprobada la validación en staging, desplegar `main` en `~/sdr-v2` (migraciones si aplican, limpieza de cachés y verificación operativa).
