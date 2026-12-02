<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\DocumentSearchService;
use App\Services\DocumentStorageService;
use App\Services\FolderPermissionService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SearchController extends Controller
{
    public function __construct(
        private readonly DocumentSearchService $searchService,
        private readonly FolderPermissionService $permissions,
        private readonly DocumentStorageService $storage,
    ) {}

    public function index(Request $request): View
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'area' => ['nullable', 'integer'],
            'folder_id' => ['nullable', 'integer'],
            'include_subfolders' => ['nullable', 'boolean'],
            'extension' => ['nullable', 'string', 'max:20'],
            'created_by' => ['nullable', 'integer'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        $user = $request->user();
        $accessibleIds = $this->permissions->accessibleFolderIds($user);
        $areaSummary = $this->permissions->authorizedAreaSummary($user, $accessibleIds);

        $areas = $areaSummary['areas'];
        $allFolders = $areaSummary['folders'];
        $requestedAreaId = ! empty($validated['area']) ? (int) $validated['area'] : null;
        $selectedArea = $requestedAreaId !== null ? $areas->firstWhere('id', $requestedAreaId) : null;

        $folderId = ! empty($validated['folder_id']) ? (int) $validated['folder_id'] : null;

        if ($requestedAreaId !== null) {
            if ($selectedArea !== null) {
                $areaSubtreeIds = $selectedArea->getAttribute('accessible_subtree_ids') ?? [$selectedArea->id];
                $folders = $allFolders->whereIn('id', $areaSubtreeIds)->values();

                if ($folderId !== null && ! in_array($folderId, $areaSubtreeIds, true)) {
                    $folderId = null;
                }
            } else {
                $folders = collect();
                $folderId = null;
            }
        } else {
            $folders = $allFolders;
        }

        $filters = [
            'q' => $validated['q'] ?? '',
            'area' => $requestedAreaId,
            'folder_id' => $folderId,
            'include_subfolders' => $request->has('include_subfolders')
                ? $request->boolean('include_subfolders')
                : true,
            'extension' => $validated['extension'] ?? '',
            'created_by' => $validated['created_by'] ?? null,
            'date_from' => $validated['date_from'] ?? null,
            'date_to' => $validated['date_to'] ?? null,
        ];

        $authors = User::query()
            ->active()
            ->orderBy('name')
            ->get(['id', 'name']);

        $documents = $this->searchService->search($user, $filters);

        return view('documents.search', [
            'documents' => $documents,
            'filters' => $filters,
            'areas' => $areas,
            'selectedArea' => $selectedArea,
            'totalAuthorizedDocumentsCount' => $areaSummary['total_documents'],
            'folders' => $folders,
            'hierarchyLabels' => $areaSummary['hierarchy_labels'],
            'rootAreaNames' => $areaSummary['root_area_names'],
            'authors' => $authors,
            'storage' => $this->storage,
        ]);
    }
}
