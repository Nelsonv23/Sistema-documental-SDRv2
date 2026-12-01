@once
    @push('scripts')
        <script>
            (function () {
                let mammothLoaderPromise = null;

                function loadExternalScript(src) {
                    return new Promise((resolve, reject) => {
                        const script = document.createElement('script');
                        script.src = src;
                        script.async = true;
                        script.onload = () => resolve();
                        script.onerror = () => reject(new Error('No se pudo cargar ' + src));
                        document.head.appendChild(script);
                    });
                }

                async function ensureMammothLoaded() {
                    if (window.mammoth && typeof window.mammoth.convertToHtml === 'function') {
                        return window.mammoth;
                    }

                    if (!mammothLoaderPromise) {
                        const candidates = [
                            @if (file_exists(public_path('vendor/mammoth/mammoth.browser.min.js')))
                                @js(asset('vendor/mammoth/mammoth.browser.min.js')),
                            @endif
                            'https://cdn.jsdelivr.net/npm/mammoth@1.8.0/mammoth.browser.min.js',
                            'https://unpkg.com/mammoth@1.8.0/mammoth.browser.min.js',
                        ];

                        mammothLoaderPromise = (async () => {
                            let lastError = null;
                            for (const src of candidates) {
                                try {
                                    await loadExternalScript(src);
                                    if (window.mammoth && typeof window.mammoth.convertToHtml === 'function') {
                                        return window.mammoth;
                                    }
                                } catch (err) {
                                    lastError = err;
                                }
                            }
                            mammothLoaderPromise = null;
                            throw lastError || new Error('Librería mammoth.browser.min.js no disponible.');
                        })();
                    }

                    return mammothLoaderPromise;
                }

                function sanitizeDocxHtml(rawHtml) {
                    const parser = new DOMParser();
                    const parsed = parser.parseFromString(rawHtml, 'text/html');
                    const blockedTags = ['script', 'style', 'iframe', 'object', 'embed', 'link', 'meta'];

                    for (const tag of blockedTags) {
                        parsed.querySelectorAll(tag).forEach((el) => el.remove());
                    }

                    parsed.querySelectorAll('*').forEach((el) => {
                        for (const attr of Array.from(el.attributes)) {
                            const name = attr.name.toLowerCase();
                            const value = attr.value.trim().toLowerCase();
                            if (name.startsWith('on') || ((name === 'href' || name === 'src') && value.startsWith('javascript:'))) {
                                el.removeAttribute(attr.name);
                            }
                        }
                    });

                    return parsed.body.innerHTML;
                }

                window.sdrRenderDocxPreview = async function ({ url, container, signal, onFallback }) {
                    if (!container || !url) {
                        return;
                    }

                    container.innerHTML = `
                        <div class="d-flex flex-column align-items-center justify-content-center py-5 text-center" style="color: var(--ta-text-muted);">
                            <div class="spinner-border spinner-border-sm text-primary mb-2" role="status" aria-hidden="true"></div>
                            <span class="small">Renderizando documento Word de forma privada en tu navegador...</span>
                        </div>
                    `;

                    try {
                        const [mammothLib, response] = await Promise.all([
                            ensureMammothLoaded(),
                            fetch(url, { credentials: 'same-origin', signal }),
                        ]);

                        if (!response.ok) {
                            throw new Error('No se pudo obtener el flujo autorizado del documento.');
                        }

                        const arrayBuffer = await response.arrayBuffer();
                        if (!arrayBuffer || arrayBuffer.byteLength === 0) {
                            throw new Error('El documento está vacío.');
                        }

                        const result = await mammothLib.convertToHtml({ arrayBuffer });
                        if (signal && signal.aborted) {
                            return;
                        }

                        const cleanHtml = sanitizeDocxHtml(result.value || '');
                        if (cleanHtml.trim() === '') {
                            container.innerHTML = '<p class="small mb-0 text-center py-4" style="color: var(--ta-text-muted);">El documento Word no contiene texto visible para mostrar.</p>';
                            return;
                        }

                        container.innerHTML = `<div class="sdr-docx-surface">${cleanHtml}</div>`;
                    } catch (err) {
                        if (err && err.name === 'AbortError') {
                            return;
                        }
                        if (typeof onFallback === 'function') {
                            onFallback(err);
                        } else {
                            container.innerHTML = '<p class="small text-danger mb-0 text-center py-4">No fue posible previsualizar este archivo DOCX en el navegador. Descárgalo para abrirlo localmente.</p>';
                        }
                    }
                };
            })();
        </script>
    @endpush
@endonce
