<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Comment;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Notification;
use App\Models\User;
use App\Services\DocumentStorageService;
use App\Services\FolderPermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(
        private readonly FolderPermissionService $permissions,
        private readonly DocumentStorageService $storage,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $isAdmin = $user->hasRole('Administrador');
        $isJefatura = ! $isAdmin && $user->hasRole('Jefatura');
        $roleScope = $isAdmin ? 'admin' : ($isJefatura ? 'jefatura' : 'colaborador');

        $accessibleIds = $this->permissions->accessibleFolderIds($user);

        $recentDocuments = $accessibleIds === []
            ? collect()
            : Document::query()
                ->active()
                ->whereIn('folder_id', $accessibleIds)
                ->with(['folder', 'currentVersion', 'creator'])
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->limit(5)
                ->get();

        $formatDistribution = $this->buildFormatDistribution($accessibleIds);

        $adminMetrics = $isAdmin ? $this->buildAdminMetrics() : [];
        $teamMetrics = ! $isAdmin ? $this->buildScopedMetrics($user, $accessibleIds, $isJefatura) : [];

        return view('dashboard.index', [
            'user' => $user,
            'roleScope' => $roleScope,
            'primaryRole' => $user->getRoleNames()->first() ?? 'Colaborador',
            'isAdmin' => $isAdmin,
            'isJefatura' => $isJefatura,
            'storage' => $this->storage,
            'adminMetrics' => $adminMetrics,
            'teamMetrics' => $teamMetrics,
            'formatDistribution' => $formatDistribution,
            'recentDocuments' => $recentDocuments,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAdminMetrics(): array
    {
        $activeDocumentsCount = Document::query()->active()->count();

        $usedBytes = (int) DocumentVersion::query()
            ->join('documents', 'documents.id', '=', 'document_versions.document_id')
            ->where('documents.status', '!=', Document::STATUS_PURGED)
            ->sum('document_versions.size');

        $quotaMb = max(1, (int) config('filesystems.hosting_quota_mb', 10240));
        $quotaBytes = $quotaMb * 1024 * 1024;
        $availableBytes = max(0, $quotaBytes - $usedBytes);
        $usagePercent = round(min(100, ($usedBytes / $quotaBytes) * 100), 1);

        $storageStatus = match (true) {
            $usagePercent >= 90 => 'danger',
            $usagePercent >= 75 => 'warning',
            default => 'normal',
        };

        $activeUsersCount = User::query()->active()->count();
        $inactiveUsersCount = User::query()->where('is_active', false)->count();

        $since24h = now()->subHours(24);
        $securityEvents24h = AuditLog::query()->where('created_at', '>=', $since24h)->count();
        $failedLogins24h = AuditLog::query()
            ->where('created_at', '>=', $since24h)
            ->whereIn('action', ['login_failed', 'login.failed', 'login_locked'])
            ->count();

        $trashedCount = Document::query()->trashed()->count();
        $trashedBytes = (int) DocumentVersion::query()
            ->join('documents', 'documents.id', '=', 'document_versions.document_id')
            ->where('documents.status', Document::STATUS_TRASHED)
            ->sum('document_versions.size');

        return [
            'activeDocumentsCount' => $activeDocumentsCount,
            'usedBytes' => $usedBytes,
            'quotaBytes' => $quotaBytes,
            'availableBytes' => $availableBytes,
            'usedFormatted' => $this->formatBytes($usedBytes, preferMb: true),
            'availableFormatted' => $this->formatBytes($availableBytes, preferMb: false),
            'quotaFormatted' => $this->formatBytes($quotaBytes, preferMb: false),
            'usagePercent' => $usagePercent,
            'storageStatus' => $storageStatus,
            'activeUsersCount' => $activeUsersCount,
            'inactiveUsersCount' => $inactiveUsersCount,
            'securityEvents24h' => $securityEvents24h,
            'failedLogins24h' => $failedLogins24h,
            'trashedCount' => $trashedCount,
            'trashedFormatted' => $this->formatBytes($trashedBytes, preferMb: false),
        ];
    }

    /**
     * @param  array<int, int>  $accessibleIds
     * @return array<string, int>
     */
    private function buildScopedMetrics(User $user, array $accessibleIds, bool $isJefatura): array
    {
        $sevenDaysAgo = now()->subDays(7);
        $thirtyDaysAgo = now()->subDays(30);

        $unreadNotificationsCount = Notification::query()
            ->where('user_id', $user->id)
            ->unread()
            ->count();

        if ($accessibleIds === []) {
            return [
                'accessibleFoldersCount' => 0,
                'accessibleDocumentsCount' => 0,
                'recentDocumentsCount' => 0,
                'recentCommentsCount' => 0,
                'myContributionsCount' => 0,
                'unreadNotificationsCount' => $unreadNotificationsCount,
            ];
        }

        $accessibleDocumentsCount = Document::query()
            ->active()
            ->whereIn('folder_id', $accessibleIds)
            ->count();

        $recentDocumentsCount = Document::query()
            ->active()
            ->whereIn('folder_id', $accessibleIds)
            ->where(function ($query) use ($sevenDaysAgo): void {
                $query->where('created_at', '>=', $sevenDaysAgo)
                    ->orWhere('updated_at', '>=', $sevenDaysAgo);
            })
            ->count();

        $recentCommentsCount = $isJefatura
            ? Comment::query()
                ->where('created_at', '>=', $sevenDaysAgo)
                ->whereHas('document', function ($query) use ($accessibleIds): void {
                    $query->active()->whereIn('folder_id', $accessibleIds);
                })
                ->count()
            : 0;

        $myContributionsCount = ! $isJefatura
            ? Document::query()
                ->active()
                ->whereIn('folder_id', $accessibleIds)
                ->where('created_by', $user->id)
                ->where(function ($query) use ($thirtyDaysAgo): void {
                    $query->where('created_at', '>=', $thirtyDaysAgo)
                        ->orWhere('updated_at', '>=', $thirtyDaysAgo);
                })
                ->count()
            : 0;

        return [
            'accessibleFoldersCount' => count($accessibleIds),
            'accessibleDocumentsCount' => $accessibleDocumentsCount,
            'recentDocumentsCount' => $recentDocumentsCount,
            'recentCommentsCount' => $recentCommentsCount,
            'myContributionsCount' => $myContributionsCount,
            'unreadNotificationsCount' => $unreadNotificationsCount,
        ];
    }

    /**
     * @param  array<int, int>  $accessibleIds
     * @return array{total: int, items: Collection<int, array<string, mixed>>}
     */
    private function buildFormatDistribution(array $accessibleIds): array
    {
        $buckets = [
            'pdf' => ['label' => 'PDF', 'color' => '#DC2626', 'class' => 'bg-red-600', 'count' => 0],
            'word' => ['label' => 'Word', 'color' => '#2563EB', 'class' => 'bg-blue-600', 'count' => 0],
            'powerpoint' => ['label' => 'PowerPoint', 'color' => '#EA580C', 'class' => 'bg-orange-600', 'count' => 0],
            'excel' => ['label' => 'Excel', 'color' => '#16A34A', 'class' => 'bg-green-600', 'count' => 0],
            'images' => ['label' => 'Imágenes', 'color' => '#7C3AED', 'class' => 'bg-purple-600', 'count' => 0],
            'other' => ['label' => 'Otros', 'color' => '#64748B', 'class' => 'bg-slate-500', 'count' => 0],
        ];

        if ($accessibleIds !== []) {
            $rows = Document::query()
                ->active()
                ->whereIn('folder_id', $accessibleIds)
                ->selectRaw("LOWER(COALESCE(extension, '')) as ext, COUNT(*) as total")
                ->groupBy('ext')
                ->get();

            foreach ($rows as $row) {
                $ext = (string) $row->ext;
                $count = (int) $row->total;

                $bucketKey = match (true) {
                    $ext === 'pdf' => 'pdf',
                    in_array($ext, ['doc', 'docx'], true) => 'word',
                    in_array($ext, ['ppt', 'pptx'], true) => 'powerpoint',
                    in_array($ext, ['xls', 'xlsx', 'csv'], true) => 'excel',
                    in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp'], true) => 'images',
                    default => 'other',
                };

                $buckets[$bucketKey]['count'] += $count;
            }
        }

        $total = array_sum(array_column($buckets, 'count'));

        $items = collect($buckets)->map(function (array $bucket) use ($total): array {
            $percent = $total > 0 ? round(($bucket['count'] / $total) * 100, 1) : 0.0;

            return [
                'label' => $bucket['label'],
                'color' => $bucket['color'],
                'class' => $bucket['class'],
                'count' => $bucket['count'],
                'percent' => $percent,
            ];
        })->values();

        return [
            'total' => $total,
            'items' => $items,
        ];
    }

    private function formatBytes(int $bytes, bool $preferMb = false): string
    {
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 2).' GB';
        }

        if ($bytes >= 1048576 || $preferMb) {
            return number_format($bytes / 1048576, 2).' MB';
        }

        if ($bytes === 0) {
            return '0 KB';
        }

        return number_format(max(1, (int) ceil($bytes / 1024))).' KB';
    }
}
