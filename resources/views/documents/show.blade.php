@extends('layouts.app')

@section('title', $document->name)

@section('breadcrumbs')
    <li><a href="{{ route('home') }}">Inicio</a></li>
    @if ($document->folder)
        <li><i data-lucide="chevron-right" class="ta-icon-xs"></i></li>
        <li><a href="{{ route('folders.show', $document->folder) }}">{{ $document->folder->name }}</a></li>
    @endif
    <li><i data-lucide="chevron-right" class="ta-icon-xs"></i></li>
    <li class="active" aria-current="page">{{ $document->name }}</li>
@endsection

@section('page-title', $document->name)
@section('page-subtitle', 'Detalle del documento, vista previa y comentarios del equipo.')

@section('page-actions')
    @if ($isInlinePreviewable)
        <a href="{{ route('documents.preview', $document) }}" target="_blank" rel="noopener" class="btn btn-outline-secondary">
            <i data-lucide="external-link" class="ta-icon-sm"></i>
            <span>Abrir vista previa</span>
        </a>
    @endif

    <a href="{{ route('documents.download', $document) }}" class="btn btn-primary">
        <i data-lucide="download" class="ta-icon-sm"></i>
        <span>Descargar</span>
    </a>

    @can('delete', $document)
        <form method="POST"
              action="{{ route('documents.destroy', $document) }}"
              onsubmit="return confirm('¿Eliminar este documento? El archivo irá a la papelera de seguridad por 60 días y solo podrá ser restaurado por un Administrador.')">
            @csrf
            @method('DELETE')
            <button type="submit" class="btn btn-outline-danger">
                <i data-lucide="trash-2" class="ta-icon-sm"></i>
                <span>Eliminar</span>
            </button>
        </form>
    @endcan
@endsection

@section('content')
    @php
        $sizeBytes = $document->currentVersion?->size ?? 0;
        $sizeLabel = $storage->formatSize($sizeBytes);
        $extLabel = strtoupper($document->extension ?: 'archivo');
        $authorLabel = $document->creator?->name ?? 'Sistema';
    @endphp

    <div class="row g-4">
        <div class="col-lg-7 d-flex flex-column gap-4">
            <div class="ta-card">
                <div class="ta-card-header d-flex justify-content-between align-items-center">
                    <h2 class="ta-card-title">Información del documento</h2>
                    <span class="ta-badge ta-badge-brand text-uppercase">{{ $document->extension ?: 'archivo' }}</span>
                </div>
                <div class="ta-card-body">
                    <dl class="row mb-0 small">
                        <dt class="col-sm-4" style="color: var(--ta-text-muted);">Carpeta</dt>
                        <dd class="col-sm-8">
                            @if ($document->folder)
                                <a href="{{ route('folders.show', $document->folder) }}">{{ $document->folder->name }}</a>
                            @endif
                        </dd>

                        <dt class="col-sm-4" style="color: var(--ta-text-muted);">Subido por</dt>
                        <dd class="col-sm-8" style="color: var(--ta-text-primary);">{{ $document->creator?->name ?? 'Sistema' }}@include('partials.user-status-tag', ['targetUser' => $document->creator])</dd>

                        <dt class="col-sm-4" style="color: var(--ta-text-muted);">Tamaño</dt>
                        <dd class="col-sm-8" style="color: var(--ta-text-primary);">{{ $sizeLabel }}</dd>

                        <dt class="col-sm-4 mb-0" style="color: var(--ta-text-muted);">Última actualización</dt>
                        <dd class="col-sm-8 mb-0" style="color: var(--ta-text-primary);">{{ $document->updated_at?->format('d/m/Y H:i') }}</dd>
                    </dl>
                </div>
            </div>

            <div class="ta-card">
                <div class="ta-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <h2 class="ta-card-title mb-0">Vista previa del documento</h2>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        @if ($isInlinePreviewable)
                            <a href="{{ route('documents.preview', $document) }}"
                               target="_blank"
                               rel="noopener"
                               class="btn btn-sm btn-outline-secondary">
                                <i data-lucide="external-link" class="ta-icon-xs"></i>
                                <span>Abrir en pestaña nueva</span>
                            </a>
                        @endif
                        <a href="{{ route('documents.download', $document) }}" class="btn btn-sm btn-primary">
                            <i data-lucide="download" class="ta-icon-xs"></i>
                            <span>Descargar archivo</span>
                        </a>
                    </div>
                </div>
                <div class="ta-card-body" style="background-color: var(--ta-bg-subtle);">
                    @if ($previewType === 'image')
                        <div class="text-center">
                            <img src="{{ route('documents.preview', $document) }}"
                                 alt="{{ $document->name }}"
                                 class="img-fluid rounded-3 border bg-white"
                                 style="max-height: 540px; object-fit: contain;">
                        </div>
                    @elseif ($previewType === 'pdf')
                        <iframe src="{{ route('documents.preview', $document) }}"
                                title="Vista previa de {{ $document->name }}"
                                class="w-100 border rounded-3 bg-white"
                                style="height: 560px;"></iframe>
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-2 px-1 small" style="color: var(--ta-text-muted);">
                            <span>Si tu navegador o dispositivo móvil no muestra el PDF embebido, ábrelo directamente.</span>
                            <a href="{{ route('documents.preview', $document) }}" target="_blank" rel="noopener" class="fw-semibold text-decoration-none">
                                Abrir PDF directamente →
                            </a>
                        </div>
                    @elseif ($previewType === 'text')
                        <iframe sandbox
                                src="{{ route('documents.preview', $document) }}"
                                title="Vista previa de {{ $document->name }}"
                                class="w-100 border rounded-3 bg-white"
                                style="height: 520px;"></iframe>
                    @elseif ($previewType === 'docx')
                        @include('partials.docx-renderer-script')
                        <div id="sdr-detail-docx-preview"
                             data-preview-url="{{ route('documents.preview', ['document' => $document, 'viewer' => 'mammoth']) }}"
                             class="rounded-3 p-3 p-md-4"
                             style="background-color: var(--sdr-surface-bg); border: 1px solid var(--sdr-border-color); min-height: 240px; max-height: 560px; overflow-y: auto;"></div>
                        <div id="sdr-detail-docx-fallback" class="ta-empty-state py-4 d-none">
                            <div class="ta-empty-state__icon mx-auto mb-3">
                                <i data-lucide="file-down" class="ta-icon"></i>
                            </div>
                            <h5 class="mb-2" style="color: var(--ta-text-primary);">No fue posible previsualizar este Word en el navegador</h5>
                            <p class="small mb-3" style="color: var(--ta-text-muted);">
                                Descarga el archivo directamente para visualizarlo en tu equipo.
                            </p>
                            <a href="{{ route('documents.download', $document) }}" class="btn btn-primary btn-sm">
                                <i data-lucide="download" class="ta-icon-xs"></i>
                                <span>Descargar archivo</span>
                            </a>
                        </div>
                    @elseif ($previewType === 'pptx')
                        @include('partials.pptx-renderer-script')
                        <div id="sdr-detail-pptx-preview"
                             data-preview-url="{{ route('documents.preview', ['document' => $document, 'viewer' => 'pptx']) }}"
                             data-download-url="{{ route('documents.download', $document) }}"
                             style="max-height: 620px; overflow-y: auto;"></div>
                        <div id="sdr-detail-pptx-fallback" class="ta-empty-state py-4 d-none">
                            <div class="ta-empty-state__icon mx-auto mb-3">
                                <i data-lucide="file-down" class="ta-icon"></i>
                            </div>
                            <h5 class="mb-2" style="color: var(--ta-text-primary);">No fue posible previsualizar esta presentación</h5>
                            <p class="small mb-3" style="color: var(--ta-text-muted);">
                                El archivo podría estar dañado o protegido con contraseña. Descárgalo directamente para abrirlo en tu equipo.
                            </p>
                            <a href="{{ route('documents.download', $document) }}" class="btn btn-primary btn-sm">
                                <i data-lucide="download" class="ta-icon-xs"></i>
                                <span>Descargar archivo</span>
                            </a>
                        </div>
                    @else
                        <div class="ta-empty-state py-5">
                            <div class="ta-empty-state__icon mx-auto mb-3">
                                <i data-lucide="file-down" class="ta-icon"></i>
                            </div>
                            <h5 class="mb-2" style="color: var(--ta-text-primary);">Este formato requiere descarga directa</h5>
                            <p class="small mb-3 mx-auto" style="max-width: 440px; color: var(--ta-text-muted);">
                                Los archivos {{ $extLabel }} no se renderizan directamente en el navegador para mantener la integridad y seguridad del documento.
                            </p>
                            <div class="d-flex flex-wrap justify-content-center gap-2 mb-4 small" style="color: var(--ta-text-muted);">
                                <span class="ta-badge ta-badge-neutral text-uppercase">{{ $extLabel }}</span>
                                <span class="ta-badge ta-badge-neutral">{{ $sizeLabel }}</span>
                                <span class="ta-badge ta-badge-neutral">Autor: {{ $authorLabel }}</span>
                            </div>
                            <a href="{{ route('documents.download', $document) }}" class="btn btn-primary">
                                <i data-lucide="download" class="ta-icon-sm"></i>
                                <span>Descargar archivo</span>
                            </a>
                        </div>
                    @endif
                </div>
            </div>
        </div>

        <div class="col-lg-5">
            <div id="comments" class="ta-card">
                <div class="ta-card-header d-flex justify-content-between align-items-center">
                    <h2 class="ta-card-title">Comentarios</h2>
                    <span class="ta-badge ta-badge-neutral">{{ $document->comments->count() }}</span>
                </div>
                <div class="ta-card-body">
                    @if ($errors->has('body'))
                        <div class="alert alert-danger border-0 small py-2 mb-3">
                            {{ $errors->first('body') }}
                        </div>
                    @endif

                    <form method="POST" action="{{ route('comments.store', $document) }}" class="mb-4">
                        @csrf
                        <label for="body" class="form-label">Agregar comentario</label>
                        <textarea id="body"
                                  name="body"
                                  rows="3"
                                  class="form-control mb-3 @error('body') is-invalid @enderror"
                                  placeholder="Escribe una nota o indicación sobre este documento..."
                                  required>{{ old('body') }}</textarea>
                        <div class="d-flex justify-content-end">
                            <button type="submit" class="btn btn-primary btn-sm">
                                <i data-lucide="send" class="ta-icon-xs"></i>
                                <span>Publicar comentario</span>
                            </button>
                        </div>
                    </form>

                    @if ($document->comments->isEmpty())
                        <p class="small text-center py-3 mb-0" style="color: var(--ta-text-muted);">
                            Aún no hay comentarios en este documento.
                        </p>
                    @else
                        <div class="d-flex flex-column gap-3">
                            @foreach ($document->comments as $comment)
                                <div class="rounded-3 p-3" style="border: 1px solid var(--ta-border-light); background-color: var(--ta-bg-subtle);">
                                    <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                                        <div>
                                            <span class="fw-semibold small" style="color: var(--ta-text-primary);">
                                                {{ $comment->user?->name ?? 'Usuario' }}@include('partials.user-status-tag', ['targetUser' => $comment->user])
                                            </span>
                                            <span class="ms-2" style="font-size: 0.75rem; color: var(--ta-text-muted);">
                                                {{ $comment->created_at?->format('d/m/Y H:i') }}
                                            </span>
                                        </div>

                                        @if ((int) $comment->user_id === (int) auth()->id() || auth()->user()->hasRole('Administrador'))
                                            <form method="POST" action="{{ route('comments.destroy', $comment) }}">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-sm btn-link text-danger p-0" style="height: auto;" title="Eliminar comentario">
                                                    <i data-lucide="trash-2" class="ta-icon-xs"></i>
                                                </button>
                                            </form>
                                        @endif
                                    </div>
                                    <p class="small mb-0" style="color: var(--ta-text-body); white-space: pre-line;">{{ $comment->body }}</p>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection

@if ($isDocx)
    @push('scripts')
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                const container = document.getElementById('sdr-detail-docx-preview');
                const fallback = document.getElementById('sdr-detail-docx-fallback');
                if (!container || typeof window.sdrRenderDocxPreview !== 'function') {
                    return;
                }

                window.sdrRenderDocxPreview({
                    url: container.dataset.previewUrl,
                    container,
                    onFallback: () => {
                        container.classList.add('d-none');
                        if (fallback) {
                            fallback.classList.remove('d-none');
                        }
                    },
                });
            });
        </script>
    @endpush
@endif

@if ($isPptx)
    @push('scripts')
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                const container = document.getElementById('sdr-detail-pptx-preview');
                const fallback = document.getElementById('sdr-detail-pptx-fallback');
                if (!container || typeof window.sdrRenderPptxPreview !== 'function') {
                    return;
                }

                let pptxCleanup = null;
                window.sdrRenderPptxPreview({
                    url: container.dataset.previewUrl,
                    container,
                    downloadUrl: container.dataset.downloadUrl,
                    onFallback: () => {
                        container.classList.add('d-none');
                        if (fallback) {
                            fallback.classList.remove('d-none');
                        }
                    },
                }).then((cleanupFn) => {
                    pptxCleanup = cleanupFn;
                });

                window.addEventListener('pagehide', () => {
                    if (typeof pptxCleanup === 'function') {
                        pptxCleanup();
                    }
                });
            });
        </script>
    @endpush
@endif
