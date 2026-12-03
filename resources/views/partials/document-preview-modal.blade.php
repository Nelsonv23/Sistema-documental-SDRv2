@include('partials.docx-renderer-script')
@include('partials.pptx-renderer-script')

<div class="modal fade" id="sdrPreviewModal" tabindex="-1" aria-labelledby="sdrPreviewModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content" style="background-color: var(--sdr-surface-bg); border: 1px solid var(--sdr-border-color); color: var(--ta-text-primary);">
            <div class="modal-header" style="border-bottom: 1px solid var(--sdr-border-color);">
                <div class="d-flex flex-column gap-1 me-3" style="min-width: 0;">
                    <h5 class="modal-title text-truncate fw-semibold mb-0" id="sdrPreviewModalTitle" style="color: var(--ta-text-primary);">
                        Vista previa
                    </h5>
                    <div class="d-flex flex-wrap align-items-center gap-2 small" style="color: var(--ta-text-muted);">
                        <span class="ta-badge ta-badge-brand text-uppercase" id="sdrPreviewMetaExt">ARCHIVO</span>
                        <span id="sdrPreviewMetaSize"></span>
                        <span>&middot;</span>
                        <span>Autor: <strong id="sdrPreviewMetaAuthor" style="color: var(--ta-text-body);">Sistema</strong></span>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>

            <div class="modal-body p-3" style="background-color: var(--ta-bg-subtle);">
                {{-- Visor Imagen --}}
                <div id="sdrPreviewImageWrap" class="text-center d-none">
                    <img id="sdrPreviewImage"
                         src=""
                         alt="Vista previa del documento"
                         class="img-fluid rounded-3 border bg-white"
                         style="max-height: 70vh; object-fit: contain;">
                </div>

                {{-- Visor PDF nativo en origen propio (sin sandbox que bloquee el plugin PDF de Brave/Chrome/Edge) --}}
                <div id="sdrPreviewPdfWrap" class="d-none">
                    <iframe id="sdrPreviewPdfFrame"
                            src="about:blank"
                            title="Vista previa PDF"
                            class="w-100 border rounded-3 bg-white"
                            style="height: 70vh;"></iframe>
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-2 px-1 small" style="color: var(--ta-text-muted);">
                        <span>Si tu navegador o dispositivo móvil no muestra el PDF embebido, ábrelo directamente.</span>
                        <a id="sdrPreviewPdfDirectLink"
                           href="#"
                           target="_blank"
                           rel="noopener"
                           class="fw-semibold text-decoration-none">
                            Abrir PDF directamente →
                        </a>
                    </div>
                </div>

                {{-- Visor TXT (sandbox estricto sin scripts) --}}
                <div id="sdrPreviewTextWrap" class="d-none">
                    <iframe id="sdrPreviewTextFrame"
                            sandbox
                            src="about:blank"
                            title="Vista previa de texto"
                            class="w-100 border rounded-3 bg-white"
                            style="height: 70vh;"></iframe>
                </div>

                {{-- Visor DOCX cliente (Mammoth) --}}
                <div id="sdrPreviewDocxWrap" class="d-none">
                    <div id="sdrPreviewDocxContainer"
                         class="rounded-3 p-3 p-md-4"
                         style="background-color: var(--sdr-surface-bg); border: 1px solid var(--sdr-border-color); min-height: 260px; max-height: 70vh; overflow-y: auto;"></div>
                </div>

                {{-- Visor PPTX cliente (JSZip) --}}
                <div id="sdrPreviewPptxWrap" class="d-none">
                    <div id="sdrPreviewPptxContainer"
                         style="max-height: 72vh; overflow-y: auto;"></div>
                </div>

                {{-- Estado sin renderizado en navegador / Fallback --}}
                <div id="sdrPreviewUnsupportedWrap" class="ta-empty-state py-5 d-none">
                    <div class="ta-empty-state__icon mx-auto mb-3">
                        <i data-lucide="file-down" class="ta-icon"></i>
                    </div>
                    <h5 class="mb-2" style="color: var(--ta-text-primary);">Este formato requiere descarga directa</h5>
                    <p id="sdrPreviewUnsupportedMessage" class="small mb-3 mx-auto" style="max-width: 460px; color: var(--ta-text-muted);">
                        Para preservar la seguridad y fidelidad del archivo original, descárgalo directamente en tu equipo.
                    </p>
                    <div class="d-flex flex-wrap justify-content-center gap-2 mb-4 small" style="color: var(--ta-text-muted);">
                        <span class="ta-badge ta-badge-neutral text-uppercase" id="sdrPreviewUnsupportedExt">ARCHIVO</span>
                        <span class="ta-badge ta-badge-neutral" id="sdrPreviewUnsupportedSize">—</span>
                        <span class="ta-badge ta-badge-neutral" id="sdrPreviewUnsupportedAuthor">Autor: Sistema</span>
                    </div>
                    <a id="sdrPreviewUnsupportedDownload" href="#" class="btn btn-primary">
                        <i data-lucide="download" class="ta-icon-sm"></i>
                        <span>Descargar archivo</span>
                    </a>
                </div>
            </div>

            <div class="modal-footer d-flex flex-wrap justify-content-between gap-2" style="border-top: 1px solid var(--sdr-border-color);">
                <a id="sdrPreviewDetailLink" href="#" class="btn btn-sm btn-outline-secondary">
                    <i data-lucide="message-square" class="ta-icon-xs"></i>
                    <span>Detalle y comentarios</span>
                </a>

                <div class="d-flex flex-wrap align-items-center gap-2">
                    <a id="sdrPreviewOpenTabBtn"
                       href="#"
                       target="_blank"
                       rel="noopener"
                       class="btn btn-sm btn-outline-secondary d-none">
                        <i data-lucide="external-link" class="ta-icon-xs"></i>
                        <span>Abrir en pestaña nueva</span>
                    </a>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">
                        Cerrar
                    </button>
                    <a id="sdrPreviewDownloadBtn" href="#" class="btn btn-sm btn-primary">
                        <i data-lucide="download" class="ta-icon-xs"></i>
                        <span>Descargar archivo</span>
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

@once
    @push('scripts')
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                const modalEl = document.getElementById('sdrPreviewModal');
                if (!modalEl || typeof bootstrap === 'undefined') {
                    return;
                }

                const bsModal = bootstrap.Modal.getOrCreateInstance(modalEl);
                const titleEl = document.getElementById('sdrPreviewModalTitle');
                const metaExtEl = document.getElementById('sdrPreviewMetaExt');
                const metaSizeEl = document.getElementById('sdrPreviewMetaSize');
                const metaAuthorEl = document.getElementById('sdrPreviewMetaAuthor');

                const imageWrap = document.getElementById('sdrPreviewImageWrap');
                const imageEl = document.getElementById('sdrPreviewImage');
                const pdfWrap = document.getElementById('sdrPreviewPdfWrap');
                const pdfFrame = document.getElementById('sdrPreviewPdfFrame');
                const pdfDirectLink = document.getElementById('sdrPreviewPdfDirectLink');
                const textWrap = document.getElementById('sdrPreviewTextWrap');
                const textFrame = document.getElementById('sdrPreviewTextFrame');
                const docxWrap = document.getElementById('sdrPreviewDocxWrap');
                const docxContainer = document.getElementById('sdrPreviewDocxContainer');
                const pptxWrap = document.getElementById('sdrPreviewPptxWrap');
                const pptxContainer = document.getElementById('sdrPreviewPptxContainer');
                const unsupportedWrap = document.getElementById('sdrPreviewUnsupportedWrap');
                const unsupportedMessage = document.getElementById('sdrPreviewUnsupportedMessage');
                const unsupportedExt = document.getElementById('sdrPreviewUnsupportedExt');
                const unsupportedSize = document.getElementById('sdrPreviewUnsupportedSize');
                const unsupportedAuthor = document.getElementById('sdrPreviewUnsupportedAuthor');
                const unsupportedDownload = document.getElementById('sdrPreviewUnsupportedDownload');

                const detailLink = document.getElementById('sdrPreviewDetailLink');
                const openTabBtn = document.getElementById('sdrPreviewOpenTabBtn');
                const downloadBtn = document.getElementById('sdrPreviewDownloadBtn');

                let activeAbortController = null;
                let activePptxCleanup = null;

                function hideAllViews() {
                    if (activeAbortController) {
                        activeAbortController.abort();
                        activeAbortController = null;
                    }

                    if (typeof activePptxCleanup === 'function') {
                        activePptxCleanup();
                        activePptxCleanup = null;
                    }

                    [imageWrap, pdfWrap, textWrap, docxWrap, pptxWrap, unsupportedWrap].forEach((el) => {
                        if (el) el.classList.add('d-none');
                    });

                    if (imageEl) imageEl.src = '';
                    if (pdfFrame) pdfFrame.src = 'about:blank';
                    if (pdfDirectLink) pdfDirectLink.href = '#';
                    if (textFrame) textFrame.src = 'about:blank';
                    if (docxContainer) docxContainer.innerHTML = '';
                    if (pptxContainer) pptxContainer.innerHTML = '';
                }

                function showUnsupportedState(message) {
                    hideAllViews();
                    if (unsupportedMessage && message) {
                        unsupportedMessage.textContent = message;
                    }
                    if (unsupportedWrap) {
                        unsupportedWrap.classList.remove('d-none');
                    }
                }

                modalEl.addEventListener('hidden.bs.modal', hideAllViews);

                document.addEventListener('click', (event) => {
                    const trigger = event.target.closest('.js-sdr-preview-trigger');
                    if (!trigger) {
                        return;
                    }

                    event.preventDefault();
                    hideAllViews();

                    const docName = trigger.dataset.docName || 'Documento';
                    const docExt = trigger.dataset.docExtension || 'ARCHIVO';
                    const docSize = trigger.dataset.docSize || '—';
                    const docAuthor = trigger.dataset.docAuthor || 'Sistema';
                    const previewType = trigger.dataset.previewType || 'unsupported';
                    const previewUrl = trigger.dataset.previewUrl || '';
                    const downloadUrl = trigger.dataset.downloadUrl || '#';
                    const detailUrl = trigger.dataset.detailUrl || '#';
                    const canOpenTab = trigger.dataset.canOpenTab === '1';

                    titleEl.textContent = docName;
                    metaExtEl.textContent = docExt;
                    metaSizeEl.textContent = docSize;
                    metaAuthorEl.textContent = docAuthor;

                    unsupportedExt.textContent = docExt;
                    unsupportedSize.textContent = docSize;
                    unsupportedAuthor.textContent = 'Autor: ' + docAuthor;
                    unsupportedDownload.href = downloadUrl;

                    downloadBtn.href = downloadUrl;
                    detailLink.href = detailUrl;

                    if (canOpenTab && previewUrl) {
                        openTabBtn.href = previewUrl;
                        openTabBtn.classList.remove('d-none');
                    } else {
                        openTabBtn.href = '#';
                        openTabBtn.classList.add('d-none');
                    }

                    if (previewType === 'image' && previewUrl) {
                        imageEl.alt = docName;
                        imageEl.onerror = () => {
                            showUnsupportedState('No se pudo cargar la imagen para vista previa. Puedes descargar el archivo.');
                        };
                        imageEl.src = previewUrl;
                        imageWrap.classList.remove('d-none');
                    } else if (previewType === 'pdf' && previewUrl) {
                        pdfFrame.title = 'Vista previa de ' + docName;
                        pdfFrame.src = previewUrl;
                        if (pdfDirectLink) {
                            pdfDirectLink.href = previewUrl;
                        }
                        pdfWrap.classList.remove('d-none');
                    } else if (previewType === 'text' && previewUrl) {
                        textFrame.title = 'Vista previa de ' + docName;
                        textFrame.src = previewUrl;
                        textWrap.classList.remove('d-none');
                    } else if (previewType === 'docx' && previewUrl && typeof window.sdrRenderDocxPreview === 'function') {
                        docxWrap.classList.remove('d-none');
                        activeAbortController = new AbortController();
                        window.sdrRenderDocxPreview({
                            url: previewUrl,
                            container: docxContainer,
                            signal: activeAbortController.signal,
                            onFallback: () => {
                                showUnsupportedState('No se pudo renderizar este archivo DOCX en el navegador. Descárgalo para abrirlo en tu equipo.');
                            },
                        });
                    } else if (previewType === 'pptx' && previewUrl && typeof window.sdrRenderPptxPreview === 'function') {
                        pptxWrap.classList.remove('d-none');
                        activeAbortController = new AbortController();
                        window.sdrRenderPptxPreview({
                            url: previewUrl,
                            container: pptxContainer,
                            downloadUrl,
                            signal: activeAbortController.signal,
                            onFallback: () => {
                                showUnsupportedState('No fue posible previsualizar esta presentación (archivo dañado o protegido con contraseña). Descárgala para abrirla en tu equipo.');
                            },
                        }).then((cleanupFn) => {
                            activePptxCleanup = cleanupFn;
                        });
                    } else {
                        showUnsupportedState('Este formato requiere descarga directa para su visualización en tu equipo.');
                    }

                    bsModal.show();
                });
            });
        </script>
    @endpush
@endonce
