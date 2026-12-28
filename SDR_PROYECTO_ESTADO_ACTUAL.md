# SDR v2 — Estado Actual del Proyecto

> **Documento vivo de seguimiento diario.** Última actualización: 2026-12-28 (rama `main` sincronizada con `origin/main`, más endurecimiento integral post-auditoría y endurecimientos de alta prioridad pendientes de commit).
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
| **Local** | `http://sdr-v2.test` | `C:\Users\NELSON\Desktop\laragon\www\sdr-v2` | MySQL 8.0.30 local · Rama `main` en `e70d3d8` + endurecimiento post-auditoría |
| **Staging / Pruebas** | `https://pruebas.sdrservicios.cl` | `~/sdr-v2-staging` | `qkncwrsb_pruebas_sdr_db2026` · Migrado, con seeders y operativo para validación de usuarios |
| **Producción** | `https://intranet.sdrservicios.cl` | `~/sdr-v2` | Pendiente de despliegue tras validación final en staging |

---

## 3. Implementación verificada en el repositorio

### Modelos (`app/Models/`)
- `User`, `Folder`, `FolderPermission`, `Document`, `DocumentVersion`, `Comment`, `Notification`, `AuditLog` (incluye catálogo centralizado `ACTION_CATALOG` y presenters `actionLabel()` / `actionBadgeClass()` / `labelFor()` / `groupFor()`).

### Migraciones y Seeders (`database/`)
- **Migraciones:** tablas base (`users`, `cache`, `jobs`), `create_permission_tables`, `add_sdr_columns_to_users_table`, `add_soft_deletes_to_users_table`, `create_folders_table`, `create_folder_permissions_table`, `create_documents_table`, `create_document_versions_table`, `create_comments_table`, `create_notifications_table`, `create_audit_logs_table`.
- **Seeders:** `DatabaseSeeder`, `RolesAndPermissionsSeeder`, `UsersSeeder`. `DatabaseSeeder` siempre ejecuta `RolesAndPermissionsSeeder` y solo ejecuta `UsersSeeder` cuando `app()->isLocal()`, evitando credenciales fijas en Staging o Producción.

### Controladores, Middleware, Políticas, Servicios y Comandos (`app/`)
- **Controladores (`app/Http/Controllers/`):**
  - `DashboardController` (`index` — Inicio `/dashboard` y `/`, KPIs por rol Administrador/Jefatura/Colaborador, cuota de hosting `hosting_quota_mb` con alertas `75%`/`90%`, distribución por formato con paleta diferenciada y últimos 5 documentos autorizados con acceso rápido a vista previa)
  - `FolderController` (`index`, `show`, `store`, `update`, `destroy`, `permissions`, `storePermission`, `destroyPermission`, `buildAccessibleTree`, `buildBreadcrumbs` — Explorador documental de dos paneles SGI en `/folders` y `/explorer` sin KPI cards superiores; en `update()` todo cambio de `parent_id` exige permiso de gestión en la carpeta destino y restringe el movimiento entre áreas distintas únicamente al rol `Administrador`)
  - `DocumentController` (`show` con redirección informativa ante documentos eliminados/inexistentes sin 404 y `destroy` con limpieza de notificaciones vinculadas), `CommentController`, `NotificationController` (`unreadCount`, `index`, `open` seguro ante 404, `markRead`, `destroy`), `ProfileController` (incluye cálculo de áreas raíz autorizadas con `DENY` absoluto y matriz de privilegios efectivos del rol en `edit`), `SearchController`
  - `Admin\AdminUserController` (incluye baja segura `destroy` con `SoftDeletes`, salvaguardas `403` de cuenta maestra/sesión activa/último admin activo, limpieza de permisos/notificaciones/tokens/sesiones, liberación de email único y auditoría inmutable; protección `isMasterAdmin()` extendida a `update()`, `updateRole()` y `toggleStatus()` para impedir que otro Administrador modifique email/contraseña, degrade o desactive la cuenta maestra), `Admin\TrashController`, `Admin\AuditLogController`
- **Middleware (`app/Http/Middleware/`):** `EnsureUserIsActive` (expulsa cuentas desactivadas o eliminadas con `SoftDeletes`)
- **Servicios (`app/Services/`):** `FolderPermissionService` (herencia, `DENY` absoluto y agregación en memoria `authorizedAreaSummary()` por áreas raíz sin N+1), `DocumentStorageService` (almacenamiento privado, clasificación de formatos previsualizables `pdf`/`img`/`txt`/`docx`/`pptx`, streaming `inline` UTF-8 con `nosniff`; `conflict_strategy === 'replace'` validado con `canReplaceDocument()` para permitir sobrescritura únicamente al creador del documento, `Jefatura` o `Administrador`), `DocumentSearchService` (búsqueda híbrida FULLTEXT + `LIKE` parametrizado parcial e insensible a mayúsculas/minúsculas sobre `utf8mb4_unicode_ci` con escape de comodines `%`/`_`, filtro en cascada por `area` raíz y filtrado estricto por carpetas autorizadas/DENY), `NotificationService` (limpieza de notificaciones al eliminar/purgar documentos o reiniciar SGI, verificación por lote sin N+1 de disponibilidad documental y resolución segura sin 404), `AuditLogger`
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
- `tests/Feature/`: `AuthTest.php`, `AdminUsersTest.php`, `FolderPermissionTest.php`, `DocumentExplorerTest.php`, `AuditTrashCommentsNotificationsTest.php`, `ProfileTest.php`, `SecurityAuditTest.php`, `ResetSgiStructureTest.php`, `ExampleTest.php`. Incluyen regresiones de cuenta maestra (`AdminUsersTest`) y de movimiento de carpetas, seeder local y reemplazo documental restringido (`SecurityAuditTest`).
- `tests/Unit/`: `ExampleTest.php`

### Últimos commits en `main` (`origin/main`)
- `e70d3d8` — Fix(ui,notifications): igualar ancho de cards en Mi Perfil y evitar error 404 en notificaciones de documentos eliminados
- `7d4eacf` — Style(profile): optimizar layout simetrico en dos niveles para Mi Perfil y matriz de permisos
- `540fde6` — Fix(ux): habilitar visor PDF inline SAMEORIGIN, simplificar metricas de formato en dashboard y limpieza sin fileinfo
- `4761cf7` — Fix(ux): habilitar visor PDF inline SAMEORIGIN, color rojo PDF en dashboard y limpieza sin fileinfo
- `0c0ab49` — Feat(sgi): agregar comando sdr:reset-sgi-structure para inicializar jerarquia oficial de 13 areas
- `b9f94e0` — Feat(explorer): agregar filtro por areas en cascada, conteo multinivel y buscador de arbol
- `bb354d5` — Feat(dashboard): separar Inicio ejecutivo por rol con control de cuota y Explorador limpio
- `21471d6` — Feat(audit): traducir acciones tecnicas a etiquetas empresariales legibles en auditoria y CSV
- `0ec61d7` — Feat(documents): agregar vista previa privada de presentaciones PowerPoint (.pptx)
- `929ff88` — Feat(documents): agregar vista previa privada de documentos en explorador, buscador y detalle
- `5793e64` — Actualizar explorador documental con arbol jerarquico de carpetas (explorador de dos paneles SGI)

---

## 4. Siguientes pasos pendientes (en orden exacto)

> **Estado en `origin/main`:** los commits hasta el Decimotercer commit (`e70d3d8`) ya fueron registrados y subidos a `origin/main`.

1. **Registrar y subir el commit de endurecimiento post-auditoría (`Decimocuarto commit`) a `origin/main`:**
   - Seguridad XSS/MIME y `DENY` en notificaciones: `app/Services/DocumentStorageService.php` (`strictInlineMimeType` por extensión, `try/catch` en `getMimeType()`, `Content-Type` explícito en `download()`), `app/Http/Controllers/DocumentController.php` (CSP estricta en vistas inline no-PDF y saneamiento de `Content-Disposition`), `app/Http/Controllers/Admin/TrashController.php` (no notificar restauración si creador está inactivo o tiene `DENY`), `app/Services/NotificationService.php` + `app/Http/Controllers/NotificationController.php` (ocultar notificaciones de documentos activos bajo `DENY`), `resources/views/partials/docx-renderer-script.blade.php` (sanitizador HTML por lista blanca), `app/Models/AuditLog.php` + `app/Http/Controllers/Admin/AuditLogController.php` + `app/Console/Commands/ArchiveOldAuditLogs.php` (`sanitizeCsvCell` contra CSV Formula Injection CWE-1236) y `public/.htaccess` (bloqueo de `.user.ini` y cabeceras `nosniff`/`Referrer-Policy`).
   - Rendimiento N+1 y estabilidad cPanel PHP 8.4: `app/Providers/AppServiceProvider.php` + `app/Services/FolderPermissionService.php` + `app/Models/{FolderPermission,Notification}.php` + `app/Observers/FolderObserver.php` (memoización `singleton` por petición HTTP con limpieza en `RequestHandled` e invalidación automática en mutaciones + `filterUsersWithAccess()` en lote), `app/Http/Controllers/CommentController.php` (inserción en lote de notificaciones), `app/Console/Commands/ResetSgiStructureCommand.php` (evita instanciar Flysystem cuando falta `ext-fileinfo` en CLI) y `app/Http/Controllers/ProfileController.php` (`Content-Type` explícito en avatares).
   - UI/UX, enlaces y modo oscuro: `resources/views/folders/show.blade.php` (breadcrumb `Explorador` -> `folders.index` y `aria-label` en buscador), `resources/views/partials/sidebar.blade.php` + `resources/views/partials/navbar.blade.php` (ruta `/documents/search` activa, reutilización de conteo de notificaciones y `data-bs-auto-close="outside"`), `resources/views/partials/document-preview-modal.blade.php` (`onerror` en imagen), `resources/views/admin/users/index.blade.php` + `resources/views/documents/search.blade.php` (ancho responsivo en filtros `md`), `public/css/tailadmin-sdr.css` (sidebar colapsado, dropdown móvil, paginación deshabilitada y contraste WCAG AA en modo oscuro), `tests/Feature/{AuditTrashCommentsNotificationsTest,DocumentExplorerTest}.php` y `SDR_PROYECTO_ESTADO_ACTUAL.md`.
   - Auditoría focalizada de Autenticación, Login y Seguridad de Sesiones (**Commit #15**): `app/Providers/FortifyServiceProvider.php` (auditoría `login_locked` en `RateLimiter::for('login')` + listener `Lockout` con respuesta localizada en español y `429` JSON), `app/Models/AuditLog.php` (`login_locked` en `ACTION_CATALOG`), `app/Http/Controllers/DashboardController.php` (inclusión de `login_locked` en métrica "Seguridad (24h)"), `app/Http/Middleware/EnsureUserIsActive.php` (cierre/invalidación de sesión también en peticiones JSON `403`), `app/Http/Controllers/Admin/AdminUserController.php` (purga de filas `sessions` al desactivar usuario), `resources/views/auth/login.blade.php` (accesibilidad del foco en botón mostrar/ocultar contraseña), `tests/Feature/AuthTest.php` y `SDR_PROYECTO_ESTADO_ACTUAL.md`.
   - Auto-sincronización parcial Zero-Reload y resiliencia de red en Explorador (**Commit #16**): `resources/views/folders/show.blade.php` (`sdrUploader` dispara `syncFolderView()` con `fetch` + `DOMParser` únicamente al concluir la cola con al menos un archivo guardado, actualizando `#sdr-folder-contents-card`, `#sdr-kpi-documents-count` y el contador del árbol lateral sin recargar ni perder scroll; conserva ítems fallidos en cola, muestra `"Lista actualizada automáticamente"`, fallback `"Reintentar sincronización"` con `pendingSync` y reconexión automática `window.addEventListener('online', ...)`), `tests/Feature/DocumentExplorerTest.php` y `SDR_PROYECTO_ESTADO_ACTUAL.md`.
   - Endurecimiento de alta prioridad post-auditoría: protección de cuenta maestra en `AdminUserController::update()`, `updateRole()` y `toggleStatus()`; autorización de gestión en carpeta destino y restricción de movimiento entre áreas a `Administrador` en `FolderController::update()`; `UsersSeeder` condicionado a `app()->isLocal()` en `DatabaseSeeder`; reemplazo documental restringido a creador/`Jefatura`/`Administrador` en `DocumentStorageService::storeUpload()` (`canReplaceDocument`); pruebas de regresión en `tests/Feature/AdminUsersTest.php` y `tests/Feature/SecurityAuditTest.php`.
2. **Desplegar los últimos cambios en Staging (`https://pruebas.sdrservicios.cl`):**
   - En `~/sdr-v2-staging`, ejecutar `git pull origin main` seguido de `php artisan migrate --force && php artisan view:clear && php artisan config:clear && php artisan route:clear`.
3. **Validación funcional con usuarios en Staging:**
   - Probar en `https://pruebas.sdrservicios.cl`: explorador jerárquico SGI de dos paneles, creación/navegación de subcarpetas, subida concurrente de documentos, permisos con `DENY` absoluto, comentarios y campana/bandeja de notificaciones, modo claro/oscuro y perfil de usuario.
4. **Paso a Producción (`https://intranet.sdrservicios.cl`):**
   - Una vez aprobada la validación en staging, desplegar `main` en `~/sdr-v2` (migraciones si aplican, limpieza de cachés y verificación operativa).
