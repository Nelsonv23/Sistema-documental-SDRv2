<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class NotificationService
{
    public function __construct(
        private readonly FolderPermissionService $permissions,
    ) {}

    /**
     * Elimina todas las notificaciones cuyo payload JSON referencia al documento indicado.
     */
    public function deleteForDocument(int $documentId): int
    {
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
        return Notification::query()
            ->where(function (Builder $query): void {
                $query->whereNotNull('data->document_id')
                    ->orWhere('data', 'like', '%/documents/%');
            })
            ->delete();
    }

    /**
     * Obtiene las últimas notificaciones para la campana del topbar con estado de disponibilidad.
     *
     * @return array<int, array<string, mixed>>
     */
    public function presentRecentForUser(User $user, int $limit = 5): array
    {
        $items = Notification::query()
            ->where('user_id', $user->id)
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
