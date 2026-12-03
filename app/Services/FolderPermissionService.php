<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Folder;
use App\Models\FolderPermission;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Role;

class FolderPermissionService
{
    /**
     * @var array<string, array<int, int>>
     */
    private array $accessibleIdsCache = [];

    public function flushCache(): void
    {
        $this->accessibleIdsCache = [];
    }

    public function canAccess(User $user, Folder $folder): bool
    {
        if ($user->is_active === false) {
            return false;
        }

        if ($user->hasRole('Administrador')) {
            return true;
        }

        if ($folder->exists) {
            return in_array((int) $folder->id, $this->accessibleFolderIds($user), true);
        }

        $ancestorIds = $this->extractAncestorIds($folder);
        $roleIds = $this->resolveUserRoleIds($user);

        $accessValues = FolderPermission::query()
            ->whereIn('folder_id', $ancestorIds)
            ->where(fn (Builder $query) => $this->scopeUserOrRoles($query, $user->id, $roleIds))
            ->pluck('access');

        if ($accessValues->contains(FolderPermission::ACCESS_DENY)) {
            return false;
        }

        return $accessValues->contains(FolderPermission::ACCESS_ALLOW);
    }

    /**
     * @return array<int, int>
     */
    public function accessibleFolderIds(User $user): array
    {
        if ($user->is_active === false) {
            return [];
        }

        $roleIds = $this->resolveUserRoleIds($user);
        sort($roleIds);
        $cacheKey = $user->id.':'.implode(',', $roleIds);

        if (isset($this->accessibleIdsCache[$cacheKey])) {
            return $this->accessibleIdsCache[$cacheKey];
        }

        if ($user->hasRole('Administrador')) {
            return $this->accessibleIdsCache[$cacheKey] = Folder::query()
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();
        }

        $rules = FolderPermission::query()
            ->join('folders', 'folders.id', '=', 'folder_permissions.folder_id')
            ->where(fn (Builder $query) => $this->scopeUserOrRoles(
                $query,
                $user->id,
                $roleIds,
                'folder_permissions.'
            ))
            ->get(['folder_permissions.access', 'folders.path']);

        $allowPaths = $rules
            ->where('access', FolderPermission::ACCESS_ALLOW)
            ->pluck('path')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($allowPaths === []) {
            return $this->accessibleIdsCache[$cacheKey] = [];
        }

        $denyPaths = $rules
            ->where('access', FolderPermission::ACCESS_DENY)
            ->pluck('path')
            ->filter()
            ->unique()
            ->values()
            ->all();

        return $this->accessibleIdsCache[$cacheKey] = Folder::query()
            ->where(function (Builder $query) use ($allowPaths): void {
                foreach ($allowPaths as $allowPath) {
                    $query->orWhere('path', 'like', $allowPath.'%');
                }
            })
            ->when($denyPaths !== [], function (Builder $query) use ($denyPaths): void {
                foreach ($denyPaths as $denyPath) {
                    $query->where('path', 'not like', $denyPath.'%');
                }
            })
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    public function grantAccess(Folder $folder, User|Role|string $subject, ?User $actor = null): FolderPermission
    {
        return $this->setAccess($folder, $subject, FolderPermission::ACCESS_ALLOW, $actor);
    }

    public function denyAccess(Folder $folder, User|Role|string $subject, ?User $actor = null): FolderPermission
    {
        return $this->setAccess($folder, $subject, FolderPermission::ACCESS_DENY, $actor);
    }

    public function revokeAccess(Folder $folder, User|Role|string $subject): int
    {
        [$subjectType, $subjectId] = $this->resolveSubject($subject);

        $deleted = FolderPermission::query()
            ->where('folder_id', $folder->id)
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->delete();

        $this->flushCache();

        return $deleted;
    }

    /**
     * Calcula en memoria las Áreas raíz autorizadas (parent_id IS NULL) con conteo acumulado
     * de subcarpetas autorizadas y documentos activos en toda su rama descendiente (sin N+1).
     *
     * @param  array<int, int>|null  $accessibleIds
     * @return array{
     *     areas: Collection<int, Folder>,
     *     total_documents: int,
     *     folders: Collection<int, Folder>,
     *     doc_counts_by_folder: array<int, int>,
     *     hierarchy_labels: array<int, string>,
     *     root_area_names: array<int, string>
     * }
     */
    public function authorizedAreaSummary(User $user, ?array $accessibleIds = null): array
    {
        $accessibleIds = $accessibleIds ?? $this->accessibleFolderIds($user);

        if ($accessibleIds === []) {
            return [
                'areas' => collect(),
                'total_documents' => 0,
                'folders' => collect(),
                'doc_counts_by_folder' => [],
                'hierarchy_labels' => [],
                'root_area_names' => [],
            ];
        }

        $folders = Folder::query()
            ->whereIn('id', $accessibleIds)
            ->orderBy('path')
            ->get(['id', 'parent_id', 'name', 'path', 'updated_at']);

        $docCountsByFolder = Document::query()
            ->active()
            ->whereIn('folder_id', $accessibleIds)
            ->selectRaw('folder_id, COUNT(*) as aggregate')
            ->groupBy('folder_id')
            ->pluck('aggregate', 'folder_id');

        $namesById = [];
        $areasById = [];

        foreach ($folders as $folder) {
            $fid = (int) $folder->id;
            $namesById[$fid] = $folder->name;

            if ($folder->parent_id === null) {
                $areasById[$fid] = $folder;
            }
        }

        // Resolver nombres de ancestros no accesibles si existen subcarpetas sueltas sin raíz visible.
        $missingAncestorIds = [];
        foreach ($folders as $folder) {
            foreach ($this->extractAncestorIds($folder) as $aid) {
                if (! isset($namesById[$aid])) {
                    $missingAncestorIds[$aid] = true;
                }
            }
        }
        if ($missingAncestorIds !== []) {
            $extraNames = Folder::query()
                ->whereIn('id', array_keys($missingAncestorIds))
                ->pluck('name', 'id');
            foreach ($extraNames as $id => $name) {
                $namesById[(int) $id] = $name;
            }
        }

        $subtreeIdsByArea = [];
        $descendantsCountByArea = [];
        $docsCountByArea = [];
        $totalDocuments = 0;

        foreach (array_keys($areasById) as $areaId) {
            $subtreeIdsByArea[$areaId] = [];
            $descendantsCountByArea[$areaId] = 0;
            $docsCountByArea[$areaId] = 0;
        }

        $hierarchyLabels = [];
        $rootAreaNames = [];

        foreach ($folders as $folder) {
            $fid = (int) $folder->id;
            $ancestorIds = $this->extractAncestorIds($folder);
            $rootId = (int) ($ancestorIds[0] ?? $fid);
            $folderDocs = (int) ($docCountsByFolder[$fid] ?? 0);
            $totalDocuments += $folderDocs;

            $hierarchyLabels[$fid] = implode(' / ', array_map(
                fn (int $aid): string => $namesById[$aid] ?? ('#'.$aid),
                $ancestorIds
            ));
            $rootAreaNames[$fid] = $namesById[$rootId] ?? $folder->name;

            if (isset($areasById[$rootId])) {
                $subtreeIdsByArea[$rootId][] = $fid;
                if ($fid !== $rootId) {
                    $descendantsCountByArea[$rootId]++;
                }
                $docsCountByArea[$rootId] += $folderDocs;
            }
        }

        $areas = collect($areasById)
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->map(function (Folder $area) use ($subtreeIdsByArea, $descendantsCountByArea, $docsCountByArea): Folder {
                $aid = (int) $area->id;
                $area->setAttribute('accessible_subtree_ids', $subtreeIdsByArea[$aid] ?? [$aid]);
                $area->setAttribute('accessible_descendants_count', $descendantsCountByArea[$aid] ?? 0);
                $area->setAttribute('cumulative_documents_count', $docsCountByArea[$aid] ?? 0);

                return $area;
            });

        $docCountsMap = [];
        foreach ($docCountsByFolder as $fid => $count) {
            $docCountsMap[(int) $fid] = (int) $count;
        }

        return [
            'areas' => $areas,
            'total_documents' => $totalDocuments,
            'folders' => $folders,
            'doc_counts_by_folder' => $docCountsMap,
            'hierarchy_labels' => $hierarchyLabels,
            'root_area_names' => $rootAreaNames,
        ];
    }

    public function resolveRootAreaId(Folder $folder): int
    {
        $ancestorIds = $this->extractAncestorIds($folder);

        return (int) ($ancestorIds[0] ?? $folder->id);
    }

    /**
     * Determina en lote qué usuarios activos pueden acceder a una carpeta respetando DENY absoluto.
     *
     * @param  Collection<int, User>  $candidates
     * @return Collection<int, User>
     */
    public function filterUsersWithAccess(Collection $candidates, Folder $folder): Collection
    {
        if ($candidates->isEmpty()) {
            return collect();
        }

        $ancestorIds = $this->extractAncestorIds($folder);
        $rules = FolderPermission::query()
            ->whereIn('folder_id', $ancestorIds)
            ->get(['subject_type', 'subject_id', 'access']);

        $deniedUserIds = [];
        $allowedUserIds = [];
        $deniedRoleIds = [];
        $allowedRoleIds = [];

        foreach ($rules as $rule) {
            $subjectId = (int) $rule->subject_id;
            if ($rule->subject_type === FolderPermission::SUBJECT_USER) {
                if ($rule->access === FolderPermission::ACCESS_DENY) {
                    $deniedUserIds[$subjectId] = true;
                } elseif ($rule->access === FolderPermission::ACCESS_ALLOW) {
                    $allowedUserIds[$subjectId] = true;
                }
            } elseif ($rule->subject_type === FolderPermission::SUBJECT_ROLE) {
                if ($rule->access === FolderPermission::ACCESS_DENY) {
                    $deniedRoleIds[$subjectId] = true;
                } elseif ($rule->access === FolderPermission::ACCESS_ALLOW) {
                    $allowedRoleIds[$subjectId] = true;
                }
            }
        }

        return $candidates->filter(function (User $candidate) use (
            $deniedUserIds,
            $allowedUserIds,
            $deniedRoleIds,
            $allowedRoleIds
        ): bool {
            if ($candidate->is_active === false) {
                return false;
            }

            if ($candidate->hasRole('Administrador')) {
                return true;
            }

            if (isset($deniedUserIds[(int) $candidate->id])) {
                return false;
            }

            $roleIds = $this->resolveUserRoleIds($candidate);
            foreach ($roleIds as $roleId) {
                if (isset($deniedRoleIds[$roleId])) {
                    return false;
                }
            }

            if (isset($allowedUserIds[(int) $candidate->id])) {
                return true;
            }

            foreach ($roleIds as $roleId) {
                if (isset($allowedRoleIds[$roleId])) {
                    return true;
                }
            }

            return false;
        })->values();
    }

    private function setAccess(Folder $folder, User|Role|string $subject, string $access, ?User $actor = null): FolderPermission
    {
        [$subjectType, $subjectId] = $this->resolveSubject($subject);

        return FolderPermission::updateOrCreate(
            [
                'folder_id' => $folder->id,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
            ],
            [
                'access' => $access,
                'created_by' => $actor?->id,
            ]
        );
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function resolveSubject(User|Role|string $subject): array
    {
        if ($subject instanceof User) {
            return [FolderPermission::SUBJECT_USER, (int) $subject->id];
        }

        if ($subject instanceof Role) {
            return [FolderPermission::SUBJECT_ROLE, (int) $subject->id];
        }

        $role = Role::findByName($subject, 'web');

        return [FolderPermission::SUBJECT_ROLE, (int) $role->id];
    }

    /**
     * @return array<int, int>
     */
    private function resolveUserRoleIds(User $user): array
    {
        if ($user->relationLoaded('roles')) {
            return $user->roles->pluck('id')->map(fn ($id): int => (int) $id)->all();
        }

        return $user->roles()->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * @return array<int, int>
     */
    private function extractAncestorIds(Folder $folder): array
    {
        $path = trim((string) $folder->path, '/');

        if ($path !== '') {
            return array_values(array_map('intval', explode('/', $path)));
        }

        return [(int) $folder->id];
    }

    /**
     * @param  array<int, int>  $roleIds
     */
    private function scopeUserOrRoles(Builder $query, int $userId, array $roleIds, string $prefix = ''): void
    {
        $query->where(function (Builder $q) use ($userId, $prefix): void {
            $q->where($prefix.'subject_type', FolderPermission::SUBJECT_USER)
                ->where($prefix.'subject_id', $userId);
        });

        if ($roleIds !== []) {
            $query->orWhere(function (Builder $q) use ($roleIds, $prefix): void {
                $q->where($prefix.'subject_type', FolderPermission::SUBJECT_ROLE)
                    ->whereIn($prefix.'subject_id', $roleIds);
            });
        }
    }
}
