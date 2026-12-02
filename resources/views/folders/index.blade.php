@extends('layouts.app')

@section('title', 'Explorador documental')

@section('breadcrumbs')
    <li><a href="{{ route('dashboard') }}">Inicio</a></li>
    <li><i data-lucide="chevron-right" class="ta-icon-xs"></i></li>
    <li class="active" aria-current="page">Explorador</li>
@endsection

@section('page-title', 'Explorador documental')
@section('page-subtitle', 'Navega por la estructura jerárquica y carpetas corporativas autorizadas para tu cuenta.')

@section('page-actions')
    @can('create', App\Models\Folder::class)
        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#newFolderModal">
            <i data-lucide="folder-plus" class="ta-icon-sm"></i>
            <span>Nueva carpeta</span>
        </button>
    @endcan
@endsection

@section('content')
    {{-- Explorador de dos paneles: Árbol jerárquico izquierda + Contenido raíz derecha --}}
    <div class="row g-3">
        <div class="col-12 col-lg-4 col-xl-3">
            @include('folders.partials.tree-panel', [
                'folderTree' => $folderTree,
                'currentFolder' => null,
                'expandedFolderIds' => $expandedFolderIds,
            ])
        </div>

        <div class="col-12 col-lg-8 col-xl-9">
            <div class="ta-card">
                <div class="ta-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <h2 class="ta-card-title">Carpetas autorizadas</h2>
                        <p class="ta-card-subtitle">Accede directamente a los espacios documentales habilitados para tu cuenta.</p>
                    </div>
                    <span class="ta-badge ta-badge-neutral">{{ $subfolders->count() }} {{ $subfolders->count() === 1 ? 'carpeta' : 'carpetas' }}</span>
                </div>

                @if ($subfolders->isEmpty())
                    <div class="ta-empty-state">
                        <div class="ta-empty-state__icon">
                            <i data-lucide="folder-open" class="ta-icon"></i>
                        </div>
                        <h5 class="mb-1">Ubicación vacía</h5>
                        <p class="small mb-0" style="color: var(--ta-text-muted);">
                            Aún no hay carpetas habilitadas para tu cuenta.
                        </p>
                    </div>
                @else
                    <div class="table-responsive">
                        <table class="table ta-table table-hover align-middle">
                            <thead>
                                <tr>
                                    <th>Nombre</th>
                                    <th>Contenido</th>
                                    <th>Actualizado</th>
                                    <th class="text-end">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($subfolders as $subfolder)
                                    @php
                                        $childFoldersCount = (int) ($subfolder->accessible_descendants_count ?? 0);
                                        $childDocsCount = (int) ($subfolder->cumulative_documents_count ?? 0);
                                    @endphp
                                    <tr>
                                        <td>
                                            <a href="{{ route('folders.show', $subfolder) }}" class="fw-semibold d-inline-flex align-items-center gap-2" style="color: var(--ta-text-primary);">
                                                <i data-lucide="folder" class="ta-icon-sm" style="color: var(--ta-brand-500);"></i>
                                                <span>{{ $subfolder->name }}</span>
                                            </a>
                                        </td>
                                        <td>
                                            <span class="ta-badge ta-badge-brand me-1">
                                                {{ $childFoldersCount }} {{ $childFoldersCount === 1 ? 'subcarpeta' : 'subcarpetas' }}
                                            </span>
                                            <span class="ta-badge ta-badge-neutral">
                                                {{ $childDocsCount }} {{ $childDocsCount === 1 ? 'archivo' : 'archivos' }}
                                            </span>
                                        </td>
                                        <td style="color: var(--ta-text-muted);">{{ $subfolder->updated_at?->format('d/m/Y H:i') }}</td>
                                        <td class="text-end">
                                            <a href="{{ route('folders.show', $subfolder) }}" class="btn btn-sm btn-outline-secondary">
                                                <i data-lucide="arrow-right" class="ta-icon-xs"></i>
                                                <span>Abrir</span>
                                            </a>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </div>

    {{-- Modal: Nueva carpeta raíz --}}
    @can('create', App\Models\Folder::class)
        <div class="modal fade" id="newFolderModal" tabindex="-1" aria-labelledby="newFolderModalLabel" aria-hidden="true">
            <div class="modal-dialog">
                <form method="POST" action="{{ route('folders.store') }}" class="modal-content">
                    @csrf
                    <div class="modal-header">
                        <h5 class="modal-title fw-semibold" id="newFolderModalLabel">Nueva carpeta raíz</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                    </div>
                    <div class="modal-body">
                        <div class="rounded-3 px-3 py-2 mb-3 small" style="background-color: var(--sdr-surface-subtle); border: 1px solid var(--sdr-border-color); color: var(--ta-text-body);">
                            <span class="fw-semibold" style="color: var(--ta-text-primary);">Ubicación:</span> Raíz
                        </div>
                        <label for="folder_name" class="form-label">Nombre de la carpeta</label>
                        <input id="folder_name"
                               type="text"
                               name="name"
                               class="form-control"
                               placeholder="Ej. Recursos Humanos"
                               required>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                        <button type="submit" class="btn btn-primary">Crear carpeta</button>
                    </div>
                </form>
            </div>
        </div>
    @endcan
@endsection
