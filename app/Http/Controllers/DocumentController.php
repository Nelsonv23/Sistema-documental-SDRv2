<?php

namespace App\Http\Controllers;

use App\Exceptions\DuplicateDocumentException;
use App\Models\Document;
use App\Models\Folder;
use App\Services\AuditLogger;
use App\Services\DocumentStorageService;
use App\Services\FolderPermissionService;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentController extends Controller
{
    public function __construct(
        private readonly DocumentStorageService $storage,
        private readonly AuditLogger $audit,
        private readonly FolderPermissionService $permissions,
        private readonly NotificationService $notifications,
    ) {}

    public function show(Request $request, Document $document): View|RedirectResponse
    {
        $document->loadMissing('folder');

        if ($document->folder !== null && ! $this->permissions->canAccess($request->user(), $document->folder)) {
            abort(403);
        }

        if ($document->status !== Document::STATUS_ACTIVE || $document->deleted_at !== null) {
            return redirect()
                ->route('folders.index')
                ->with('info', 'El documento asociado ya fue eliminado del repositorio.');
        }

        $this->authorize('view', $document);

        $document->load([
            'folder',
            'currentVersion',
            'creator',
            'comments' => fn ($query) => $query->with('user')->latest(),
        ]);

        return view('documents.show', [
            'document' => $document,
            'storage' => $this->storage,
            'previewType' => $this->storage->previewType($document->extension),
            'isInlinePreviewable' => $this->storage->isPreviewable($document->extension),
            'isPreviewable' => $this->storage->isModalPreviewable($document->extension),
            'isImage' => $this->storage->isImage($document->extension),
            'isDocx' => $this->storage->isDocx($document->extension),
            'isPptx' => $this->storage->isPptx($document->extension),
        ]);
    }

    public function checkDuplicate(Request $request, Folder $folder): JsonResponse
    {
        $this->authorize('create', [Document::class, $folder]);
        $request->session()->save();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        return response()->json(
            $this->storage->checkDuplicate($folder, $validated['name'])
        );
    }

    public function store(Request $request, Folder $folder): JsonResponse|RedirectResponse
    {
        $this->authorize('create', [Document::class, $folder]);

        $user = $request->user();

        // Liberar bloqueo de sesión temprano para permitir subidas concurrentes sin contención.
        $request->session()->save();

        $validated = $request->validate([
            'file' => ['required', 'file', 'max:61440'],
            'conflict_strategy' => ['nullable', 'string', 'in:reject,replace,keep_both'],
        ]);

        $strategy = $validated['conflict_strategy'] ?? DocumentStorageService::CONFLICT_REJECT;

        try {
            $document = $this->storage->storeUpload(
                $folder,
                $request->file('file'),
                $user,
                $strategy
            );
        } catch (DuplicateDocumentException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'duplicate' => true,
                    'message' => $e->getMessage(),
                ], 409);
            }

            return back()->with('error', $e->getMessage());
        }

        $versionNumber = $document->currentVersion?->version_number ?? 1;
        $action = $versionNumber > 1 ? 'document.replaced' : 'document.uploaded';

        $this->audit->log($action, $document, [
            'folder_id' => $folder->id,
            'version_number' => $versionNumber,
            'sha256' => $document->currentVersion?->sha256,
            'size' => $document->currentVersion?->size,
        ], $user);

        if ($request->expectsJson()) {
            return response()->json([
                'id' => $document->id,
                'name' => $document->name,
                'extension' => $document->extension,
                'version_number' => $versionNumber,
                'size' => $document->currentVersion?->size ?? 0,
                'previewable' => $this->storage->isPreviewable($document->extension),
                'preview_url' => route('documents.preview', $document),
                'download_url' => route('documents.download', $document),
            ], 201);
        }

        return redirect()
            ->route('folders.show', $folder)
            ->with('status', "Documento \"{$document->name}\" subido correctamente.");
    }

    public function preview(Request $request, Document $document): StreamedResponse
    {
        $this->authorize('view', $document);
        $user = $request->user();
        $request->session()->save();

        $document->loadMissing('currentVersion');

        $isInline = $this->storage->isPreviewable($document->extension);
        $isDocxClientPreview = $request->query('viewer') === 'mammoth' && $this->storage->isDocx($document->extension);
        $isPptxPreview = $this->storage->isPptx($document->extension);

        $viewerType = $isPptxPreview
            ? 'pptx'
            : ($isDocxClientPreview ? 'mammoth' : ($isInline ? 'inline' : 'download'));

        $this->audit->log(($isInline || $isDocxClientPreview || $isPptxPreview) ? 'document.viewed' : 'document.downloaded', $document, [
            'folder_id' => $document->folder_id,
            'viewer' => $viewerType,
        ], $user);

        $response = $this->storage->streamResponse($document, inline: true);
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');

        $isPdf = strtolower((string) $document->extension) === 'pdf';
        $response->headers->set(
            'Content-Security-Policy',
            $isPdf
                ? "frame-ancestors 'self'"
                : "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; frame-ancestors 'self'"
        );

        if ($isInline || $isPptxPreview) {
            $disposition = (string) $response->headers->get('Content-Disposition');
            if ($disposition === '' || ! str_starts_with(strtolower($disposition), 'inline')) {
                $safeName = str_replace(['"', ';', "\r", "\n"], '', $document->name);
                $response->headers->set('Content-Disposition', 'inline; filename="'.$safeName.'"');
            }
        }

        return $response;
    }

    public function download(Request $request, Document $document): StreamedResponse
    {
        $this->authorize('download', $document);
        $user = $request->user();
        $request->session()->save();

        $document->loadMissing('currentVersion');

        $this->audit->log('document.downloaded', $document, [
            'folder_id' => $document->folder_id,
        ], $user);

        return $this->storage->streamResponse($document, inline: false);
    }

    public function destroy(Request $request, Document $document): RedirectResponse
    {
        $this->authorize('delete', $document);

        DB::transaction(function () use ($request, $document): void {
            $document->forceFill([
                'status' => Document::STATUS_TRASHED,
                'deleted_at' => now(),
                'deleted_by' => $request->user()->id,
            ])->save();

            $this->notifications->deleteForDocument((int) $document->id);

            $this->audit->log('document.deleted', $document, [
                'folder_id' => $document->folder_id,
            ], $request->user());
        });

        return redirect()
            ->route('folders.show', $document->folder_id)
            ->with('status', "Documento \"{$document->name}\" enviado a la papelera.");
    }
}
