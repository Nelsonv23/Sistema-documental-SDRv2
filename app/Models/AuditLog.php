<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class AuditLog extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * Catálogo centralizado de acciones auditables: etiqueta en español, clase semántica y grupo.
     *
     * @var array<string, array{label: string, badge: string, group: string}>
     */
    public const ACTION_CATALOG = [
        'login' => [
            'label' => 'Inicio de sesión',
            'badge' => 'ta-badge-success',
            'group' => 'Autenticación',
        ],
        'logout' => [
            'label' => 'Cierre de sesión',
            'badge' => 'ta-badge-neutral',
            'group' => 'Autenticación',
        ],
        'login_failed' => [
            'label' => 'Intento de acceso fallido',
            'badge' => 'ta-badge-danger',
            'group' => 'Autenticación',
        ],
        'login_locked' => [
            'label' => 'Acceso bloqueado por intentos fallidos',
            'badge' => 'ta-badge-warning',
            'group' => 'Autenticación',
        ],
        'login.failed' => [
            'label' => 'Intento de acceso fallido',
            'badge' => 'ta-badge-danger',
            'group' => 'Autenticación',
        ],
        'document.uploaded' => [
            'label' => 'Documento subido',
            'badge' => 'ta-badge-success',
            'group' => 'Documentos',
        ],
        'document.replaced' => [
            'label' => 'Documento actualizado (nueva versión)',
            'badge' => 'ta-badge-info',
            'group' => 'Documentos',
        ],
        'document.viewed' => [
            'label' => 'Documento visualizado',
            'badge' => 'ta-badge-info',
            'group' => 'Documentos',
        ],
        'document.downloaded' => [
            'label' => 'Documento descargado',
            'badge' => 'ta-badge-neutral',
            'group' => 'Documentos',
        ],
        'document.deleted' => [
            'label' => 'Documento enviado a papelera',
            'badge' => 'ta-badge-warning',
            'group' => 'Documentos',
        ],
        'document.restored' => [
            'label' => 'Documento restaurado de papelera',
            'badge' => 'ta-badge-success',
            'group' => 'Documentos',
        ],
        'document.purged' => [
            'label' => 'Documento purgado definitivamente',
            'badge' => 'ta-badge-danger',
            'group' => 'Documentos',
        ],
        'folder.created' => [
            'label' => 'Carpeta creada',
            'badge' => 'ta-badge-success',
            'group' => 'Carpetas y permisos',
        ],
        'folder.moved' => [
            'label' => 'Carpeta movida o renombrada',
            'badge' => 'ta-badge-info',
            'group' => 'Carpetas y permisos',
        ],
        'folder.deleted' => [
            'label' => 'Carpeta eliminada',
            'badge' => 'ta-badge-danger',
            'group' => 'Carpetas y permisos',
        ],
        'folder.permissions_updated' => [
            'label' => 'Permisos de carpeta actualizados',
            'badge' => 'ta-badge-warning',
            'group' => 'Carpetas y permisos',
        ],
        'comment.created' => [
            'label' => 'Comentario publicado',
            'badge' => 'ta-badge-info',
            'group' => 'Comentarios',
        ],
        'comment.deleted' => [
            'label' => 'Comentario eliminado',
            'badge' => 'ta-badge-warning',
            'group' => 'Comentarios',
        ],
        'user.created' => [
            'label' => 'Usuario creado',
            'badge' => 'ta-badge-success',
            'group' => 'Usuarios y perfil',
        ],
        'user.updated' => [
            'label' => 'Usuario actualizado',
            'badge' => 'ta-badge-info',
            'group' => 'Usuarios y perfil',
        ],
        'user.role_updated' => [
            'label' => 'Rol de usuario actualizado',
            'badge' => 'ta-badge-warning',
            'group' => 'Usuarios y perfil',
        ],
        'user.status_toggled' => [
            'label' => 'Estado de usuario cambiado',
            'badge' => 'ta-badge-warning',
            'group' => 'Usuarios y perfil',
        ],
        'user.deleted' => [
            'label' => 'Usuario eliminado',
            'badge' => 'ta-badge-danger',
            'group' => 'Usuarios y perfil',
        ],
        'profile.updated' => [
            'label' => 'Perfil actualizado',
            'badge' => 'ta-badge-info',
            'group' => 'Usuarios y perfil',
        ],
        'profile.avatar_updated' => [
            'label' => 'Foto de perfil actualizada',
            'badge' => 'ta-badge-info',
            'group' => 'Usuarios y perfil',
        ],
        'profile.password_changed' => [
            'label' => 'Contraseña de perfil cambiada',
            'badge' => 'ta-badge-warning',
            'group' => 'Usuarios y perfil',
        ],
        'audit.exported' => [
            'label' => 'Auditoría exportada (CSV)',
            'badge' => 'ta-badge-neutral',
            'group' => 'Sistema y auditoría',
        ],
        'audit.archived' => [
            'label' => 'Auditoría histórica archivada',
            'badge' => 'ta-badge-neutral',
            'group' => 'Sistema y auditoría',
        ],
        'system.structure_reset' => [
            'label' => 'Estructura SGI reinicializada',
            'badge' => 'ta-badge-danger',
            'group' => 'Sistema y auditoría',
        ],
    ];

    protected $fillable = [
        'actor_id',
        'actor_name',
        'actor_email',
        'action',
        'target_type',
        'target_id',
        'target_label',
        'metadata',
        'ip_address',
        'user_agent',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Los registros de auditoría son inmutables y no pueden modificarse.');
        });

        static::deleting(function (): void {
            throw new LogicException('Los registros de auditoría son inmutables y no pueden eliminarse.');
        });
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id')->withTrashed();
    }

    public function scopeAction(Builder $query, string $action): Builder
    {
        return $query->where('action', $action);
    }

    public function scopeRecent(Builder $query): Builder
    {
        return $query->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * Neutraliza inyección de fórmulas en celdas CSV (CWE-1236) al abrir en Excel/LibreOffice.
     */
    public static function sanitizeCsvCell(mixed $value): string
    {
        $text = (string) ($value ?? '');

        if ($text !== '' && preg_match('/^[\t\r ]*[=+\-@]/', $text) === 1) {
            return "'".$text;
        }

        return $text;
    }

    public static function labelFor(string $action): string
    {
        if (isset(self::ACTION_CATALOG[$action])) {
            return self::ACTION_CATALOG[$action]['label'];
        }

        $formatted = trim(str_replace(['.', '_'], ' ', $action));

        return $formatted !== '' ? mb_strtoupper(mb_substr($formatted, 0, 1)).mb_substr($formatted, 1) : 'Evento del sistema';
    }

    public static function badgeClassFor(string $action): string
    {
        return self::ACTION_CATALOG[$action]['badge'] ?? 'ta-badge-neutral';
    }

    public static function groupFor(string $action): string
    {
        return self::ACTION_CATALOG[$action]['group'] ?? 'Otros eventos';
    }

    public function actionLabel(): string
    {
        return self::labelFor((string) $this->action);
    }

    public function actionBadgeClass(): string
    {
        return self::badgeClassFor((string) $this->action);
    }
}
