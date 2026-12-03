<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class NotificationService
{
    /**
     * @var array<int, array<int, int>>
     */
    private array $hiddenIdsCache = [];

    /**
     * @var array<int, int>
     */
    private array $unreadCountCache = [];

    public function __construct(
        private readonly FolderPermissionService $permissions,
    ) {}

    public function flushCache(): void
    {
        $this->hiddenIdsCache = [];
        $this->unreadCountCache = [];
    }

    /**
     * Elimina todas las notificaciones cuyo payload JSON referencia al documento indicado.
     */
    public function deleteForDocument(int $documentId): int
    {
        $this->flushCache();

        return Notification::query()
            ->where(function (Builder $query) use ($documentId): void {
                $query->where('data->document_id', $documentId)
                    ->orWhere('data->document_id', (string) $documentId);
            })
            ->delete();
    }

    /**
     * Elimina todas las notificaciones vinculadas a documentos (usado al reiniciar la estructura SGI).
     */
    public function deleteDocumentLinkedNotifications(): int
    {
        $this->flushCache();

        return Notification::query()
            ->where(function (Builder $query): void {
                $query->whereNotNull('data->document_id')
                    ->orWhere('data', 'like', '%/documents/%');
            })
            ->delete();
    }

    /**
     * IDs de notificaciones que apuntan a documentos activos en carpetas bloqueadas por DENY o sin permiso.
     * Se ocultan completamente para no filtrar nombres de documentos restringidos.
     *
     * @return array<int, int>
     */
    public function hiddenNotificationIdsForUser(User $user): array
    {
        $userId = (int) $user->id;
        if (isset($this->hiddenIdsCache[$userId])) {
            return $this->hiddenIdsCache[$userId];
        }

        if ($user->hasRole('Administrador')) {
            return $this->hiddenIdsCache[$userId] = [];
        }

        $items = Notification::query()
            ->where('user_id', $userId)
            ->get(['id', 'data']);

        if ($items->isEmpty()) {
            return $this->hiddenIdsCache[$userId] = [];
        }

        $docIdByNotifId = [];
        $docIds = [];
        foreach ($items as $item) {
            $docId = $this->extractDocumentId($item);
            if ($docId !== null) {
                $docIdByNotifId[(int) $item->id] = $docId;
                $docIds[$docId] = true;
            }
        }

        if ($docIds === []) {
            return $this->hiddenIdsCache[$userId] = [];
        }

        $activeDocs = Document::query()
            ->active()
            ->whereIn('id', array_keys($docIds))
            ->pluck('folder_id', 'id');

        if ($activeDocs->isEmpty()) {
            return $this->hiddenIdsCache[$userId] = [];
        }

        $accessibleFolderSet = array_flip($this->permissions->accessibleFolderIds($user));
        $hidden = [];

        foreach ($docIdByNotifId as $notifId => $docId) {
            if (! $activeDocs->has($docId)) {
                continue;
            }

            $folderId = (int) $activeDocs->get($docId);
            if (! isset($accessibleFolderSet[$folderId])) {
                $hidden[] = $notifId;
            }
        }

        return $this->hiddenIdsCache[$userId] = $hidden;
    }

    public function visibleQueryForUser(User $user): Builder
    {
        $hiddenIds = $this->hiddenNotificationIdsForUser($user);

        return Notification::query()
            ->where('user_id', $user->id)
            ->when($hiddenIds !== [], static fn (Builder $query) => $query->whereNotIn('id', $hiddenIds));
    }

    public function unreadCountForUser(User $user): int
    {
        $userId = (int) $user->id;
        if (isset($this->unreadCountCache[$userId])) {
            return $this->unreadCountCache[$userId];
        }

        return $this->unreadCountCache[$userId] = $this->visibleQueryForUser($user)
            ->whereNull('read_at')
            ->count();
    }

    /**
     * Obtiene las últimas notificaciones visibles para la campana del topbar con estado de disponibilidad.
     *
     * @return array<int, array<string, mixed>>
     */
    public function presentRecentForUser(User $user, int $limit = 5): array
    {
        $items = $this->visibleQueryForUser($user)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'type', 'title', 'body', 'data', 'read_at', 'created_at']);

        return $this->presentCollection($user, $items)
            ->map(static fn (array $entry): array => [
                'id' => $entry['notification']->id,
                'title' => $entry['notification']->title,
                'body' => $entry['notification']->body,
                'url' => $entry['is_available']
                    ? ($entry['notification']->data['url'] ?? route('notifications.index'))
                    : null,
                'open_url' => $entry['open_url'],
                'is_unread' => $entry['notification']->read_at === null,
                'is_available' => $entry['is_available'],
                'unavailable_label' => $entry['unavailable_label'],
                'time_ago' => $entry['notification']->created_at?->diffForHumans() ?? '',
            ])
            ->values()
            ->all();
    }

    /**
     * Enriquecimiento por lote (sin consultas N+1) de disponibilidad del documento asociado.
     *
     * @param  Collection<int, Notification>  $notifications
     * @return Collection<int, array{
     *     notification: Notification,
     *     document_id: ?int,
     *     is_available: bool,
     *     unavailable_label: ?string,
     *     open_url: ?string
     * }>
     */
    public function presentCollection(User $user, Collection $notifications): Collection
    {
        $extractedDocIds = [];
        foreach ($notifications as $notification) {
            $docId = $this->extractDocumentId($notification);
            if ($docId !== null) {
                $extractedDocIds[$docId] = true;
            }
        }

        $documentsById = $extractedDocIds === []
            ? collect()
            : Document::query()
                ->whereIn('id', array_keys($extractedDocIds))
                ->get(['id', 'folder_id', 'status', 'deleted_at'])
                ->keyBy('id');

        $accessibleFolderSet = $extractedDocIds === []
            ? []
            : array_flip($this->permissions->accessibleFolderIds($user));

        return $notifications->map(function (Notification $notification) use ($documentsById, $accessibleFolderSet): array {
            $docId = $this->extractDocumentId($notification);
            $hasUrl = ! empty($notification->data['url']);

            if ($docId === null) {
                return [
                    'notification' => $notification,
                    'document_id' => null,
                    'is_available' => $hasUrl,
                    'unavailable_label' => null,
                    'open_url' => $hasUrl ? route('notifications.open', $notification) : null,
                ];
            }

            /** @var Document|null $document */
            $document = $documentsById->get($docId);

            if (! $document || $document->status !== Document::STATUS_ACTIVE || $document->deleted_at !== null) {
                return [
                    'notification' => $notification,
                    'document_id' => $docId,
                    'is_available' => false,
                    'unavailable_label' => 'Documento eliminado',
                    'open_url' => null,
                ];
            }

            if (! isset($accessibleFolderSet[(int) $document->folder_id])) {
                return [
                    'notification' => $notification,
                    'document_id' => $docId,
                    'is_available' => false,
                    'unavailable_label' => 'Sin acceso',
                    'open_url' => null,
                ];
            }

            return [
                'notification' => $notification,
                'document_id' => $docId,
                'is_available' => true,
                'unavailable_label' => null,
                'open_url' => $hasUrl ? route('notifications.open', $notification) : route('documents.show', $document),
            ];
        });
    }

    /**
     * Evalúa una notificación individual al intentar abrirla desde su ruta directa.
     *
     * @return array{available: bool, reason: ?string, message: ?string, target_url: string}
     */
    public function resolveOpenTarget(User $user, Notification $notification): array
    {
        $docId = $this->extractDocumentId($notification);
        $fallbackUrl = route('notifications.index');
        $rawUrl = $notification->data['url'] ?? null;

        if ($docId === null) {
            return [
                'available' => true,
                'reason' => null,
                'message' => null,
                'target_url' => is_string($rawUrl) && $rawUrl !== '' ? $rawUrl : $fallbackUrl,
            ];
        }

        $document = Document::query()->with('folder')->find($docId);

        if (! $document || $document->status !== Document::STATUS_ACTIVE || $document->deleted_at !== null) {
            return [
                'available' => false,
                'reason' => 'deleted',
                'message' => 'El documento asociado ya fue eliminado del repositorio.',
                'target_url' => $fallbackUrl,
            ];
        }

        if (! $document->folder || ! $this->permissions->canAccess($user, $document->folder)) {
            return [
                'available' => false,
                'reason' => 'forbidden',
                'message' => 'Ya no cuentas con permisos para acceder al documento asociado.',
                'target_url' => $fallbackUrl,
            ];
        }

        return [
            'available' => true,
            'reason' => null,
            'message' => null,
            'target_url' => is_string($rawUrl) && $rawUrl !== '' ? $rawUrl : route('documents.show', $document),
        ];
    }

    public function extractDocumentId(Notification $notification): ?int
    {
        $rawId = $notification->data['document_id'] ?? null;
        if (is_numeric($rawId) && (int) $rawId > 0) {
            return (int) $rawId;
        }

        $url = (string) ($notification->data['url'] ?? '');
        if ($url !== '' && preg_match('#/documents/(\d+)(?:[/?#]|$)#', $url, $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
    }
}
