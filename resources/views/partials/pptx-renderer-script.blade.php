@once
    @push('scripts')
        <script defer src="{{ asset('vendor/jszip/jszip.min.js') }}"></script>
        <script>
            (function () {
                let jsZipLoaderPromise = null;

                function ensureJsZipLoaded() {
                    if (window.JSZip) {
                        return Promise.resolve(window.JSZip);
                    }

                    if (!jsZipLoaderPromise) {
                        jsZipLoaderPromise = new Promise((resolve, reject) => {
                            const script = document.createElement('script');
                            script.src = "{{ asset('vendor/jszip/jszip.min.js') }}";
                            script.async = true;
                            script.onload = () => {
                                if (window.JSZip) {
                                    resolve(window.JSZip);
                                } else {
                                    jsZipLoaderPromise = null;
                                    reject(new Error('JSZip no se inicializó correctamente.'));
                                }
                            };
                            script.onerror = () => {
                                jsZipLoaderPromise = null;
                                reject(new Error('No se pudo cargar la librería local JSZip.'));
                            };
                            document.head.appendChild(script);
                        });
                    }

                    return jsZipLoaderPromise;
                }

                function resolveZipPath(baseDir, target) {
                    const cleanTarget = String(target || '').replace(/\\/g, '/').trim();
                    if (!cleanTarget) {
                        return '';
                    }
                    if (cleanTarget.startsWith('/')) {
                        return cleanTarget.replace(/^\/+/, '');
                    }

                    const parts = baseDir ? baseDir.split('/').filter(Boolean) : [];
                    for (const seg of cleanTarget.split('/')) {
                        if (!seg || seg === '.') {
                            continue;
                        }
                        if (seg === '..') {
                            parts.pop();
                        } else {
                            parts.push(seg);
                        }
                    }

                    return parts.join('/');
                }

                function detectImageMime(path) {
                    const ext = String(path || '').split('.').pop().toLowerCase();
                    const map = {
                        png: 'image/png',
                        jpg: 'image/jpeg',
                        jpeg: 'image/jpeg',
                        gif: 'image/gif',
                        webp: 'image/webp',
                        svg: 'image/svg+xml',
                        bmp: 'image/bmp',
                    };

                    return map[ext] || null;
                }

                function getChildrenByLocalName(parent, localName) {
                    if (!parent) {
                        return [];
                    }
                    const matches = [];
                    const all = parent.getElementsByTagName('*');
                    for (let i = 0; i < all.length; i++) {
                        if (all[i].localName === localName) {
                            matches.push(all[i]);
                        }
                    }
                    return matches;
                }

                function extractSlideBlocks(slideDoc) {
                    const blocks = [];
                    const seenShapes = new Set();
                    const shapes = getChildrenByLocalName(slideDoc, 'sp');

                    const processTxBody = (txBody, phType) => {
                        const isTitleShape = ['title', 'ctrTitle'].includes(phType);
                        const isSubtitleShape = phType === 'subTitle';
                        const paragraphs = getChildrenByLocalName(txBody, 'p');

                        for (const p of paragraphs) {
                            const textNodes = getChildrenByLocalName(p, 't');
                            let line = '';
                            for (const tNode of textNodes) {
                                line += tNode.textContent || '';
                            }
                            line = line.replace(/\s+/g, ' ').trim();
                            if (!line) {
                                continue;
                            }

                            const pPr = getChildrenByLocalName(p, 'pPr')[0] || null;
                            const hasBuNone = pPr ? getChildrenByLocalName(pPr, 'buNone').length > 0 : false;
                            const hasBulletMarker = pPr
                                ? (getChildrenByLocalName(pPr, 'buChar').length > 0 || getChildrenByLocalName(pPr, 'buAutoNum').length > 0)
                                : false;
                            const lvl = pPr && pPr.getAttribute('lvl') ? Math.min(3, Math.max(0, parseInt(pPr.getAttribute('lvl'), 10) || 0)) : 0;

                            if (isTitleShape) {
                                blocks.push({ kind: 'title', text: line, level: 0 });
                            } else if (isSubtitleShape) {
                                blocks.push({ kind: 'subtitle', text: line, level: 0 });
                            } else if (!hasBuNone && (hasBulletMarker || lvl > 0)) {
                                blocks.push({ kind: 'bullet', text: line, level: lvl });
                            } else {
                                blocks.push({ kind: 'paragraph', text: line, level: 0 });
                            }
                        }
                    };

                    for (const sp of shapes) {
                        seenShapes.add(sp);
                        const ph = getChildrenByLocalName(sp, 'ph')[0] || null;
                        const phType = ph ? (ph.getAttribute('type') || '') : '';
                        const txBodies = getChildrenByLocalName(sp, 'txBody');
                        for (const txBody of txBodies) {
                            processTxBody(txBody, phType);
                        }
                    }

                    // Incluir textos dentro de tablas u otros contenedores fuera de p:sp
                    const allTxBodies = getChildrenByLocalName(slideDoc, 'txBody');
                    for (const txBody of allTxBodies) {
                        let parent = txBody.parentNode;
                        let insideSeenShape = false;
                        while (parent) {
                            if (seenShapes.has(parent)) {
                                insideSeenShape = true;
                                break;
                            }
                            parent = parent.parentNode;
                        }
                        if (!insideSeenShape) {
                            processTxBody(txBody, '');
                        }
                    }

                    return blocks;
                }

                async function extractSlideImages(zipFilesMap, slideNum, slideDoc, blobUrlsRegistry) {
                    const relsPath = `ppt/slides/_rels/slide${slideNum}.xml.rels`;
                    const relsEntry = zipFilesMap.get(relsPath.toLowerCase());
                    if (!relsEntry) {
                        return [];
                    }

                    const relsXml = await relsEntry.async('string');
                    const relsDoc = new DOMParser().parseFromString(relsXml, 'application/xml');
                    if (relsDoc.querySelector('parsererror')) {
                        return [];
                    }

                    const imageTargetsById = new Map();
                    const relationships = getChildrenByLocalName(relsDoc, 'Relationship');
                    for (const rel of relationships) {
                        const type = rel.getAttribute('Type') || '';
                        const targetMode = rel.getAttribute('TargetMode') || '';
                        const id = rel.getAttribute('Id') || '';
                        const target = rel.getAttribute('Target') || '';

                        if (!type.toLowerCase().endsWith('/image') || targetMode.toLowerCase() === 'external') {
                            continue;
                        }

                        const resolved = resolveZipPath('ppt/slides', target);
                        if (id && resolved) {
                            imageTargetsById.set(id, resolved);
                        }
                    }

                    if (imageTargetsById.size === 0) {
                        return [];
                    }

                    const orderedPaths = [];
                    const seenPaths = new Set();
                    const blips = getChildrenByLocalName(slideDoc, 'blip');
                    for (const blip of blips) {
                        const embedId = blip.getAttribute('r:embed')
                            || blip.getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'embed')
                            || '';
                        const targetPath = imageTargetsById.get(embedId);
                        if (targetPath && !seenPaths.has(targetPath)) {
                            seenPaths.add(targetPath);
                            orderedPaths.push(targetPath);
                        }
                    }

                    for (const [, targetPath] of imageTargetsById) {
                        if (!seenPaths.has(targetPath)) {
                            seenPaths.add(targetPath);
                            orderedPaths.push(targetPath);
                        }
                    }

                    const urls = [];
                    for (const path of orderedPaths) {
                        const mime = detectImageMime(path);
                        if (!mime) {
                            continue;
                        }
                        const mediaEntry = zipFilesMap.get(path.toLowerCase());
                        if (!mediaEntry) {
                            continue;
                        }
                        const rawBytes = await mediaEntry.async('uint8array');
                        const blob = new Blob([rawBytes], { type: mime });
                        const objectUrl = URL.createObjectURL(blob);
                        blobUrlsRegistry.push(objectUrl);
                        urls.push(objectUrl);
                    }

                    return urls;
                }

                window.sdrRenderPptxPreview = async function ({ url, container, downloadUrl, signal, onFallback }) {
                    if (!container || !url) {
                        return () => {};
                    }

                    const createdBlobUrls = [];
                    const cleanup = () => {
                        while (createdBlobUrls.length > 0) {
                            const blobUrl = createdBlobUrls.pop();
                            try {
                                URL.revokeObjectURL(blobUrl);
                            } catch (_) {}
                        }
                    };

                    container.innerHTML = `
                        <div class="d-flex flex-column align-items-center justify-content-center py-5 text-center" style="color: var(--ta-text-muted);">
                            <div class="spinner-border spinner-border-sm text-primary mb-2" role="status" aria-hidden="true"></div>
                            <span class="small">Descomprimiendo presentación PowerPoint de forma privada en tu navegador...</span>
                        </div>
                    `;

                    try {
                        const [JSZipLib, response] = await Promise.all([
                            ensureJsZipLoaded(),
                            fetch(url, { credentials: 'same-origin', signal }),
                        ]);

                        if (!response.ok) {
                            throw new Error('No se pudo obtener el flujo autorizado de la presentación.');
                        }

                        const arrayBuffer = await response.arrayBuffer();
                        if (!arrayBuffer || arrayBuffer.byteLength === 0) {
                            throw new Error('El archivo PPTX está vacío.');
                        }

                        const zip = await JSZipLib.loadAsync(arrayBuffer);
                        if (signal && signal.aborted) {
                            cleanup();
                            return cleanup;
                        }

                        const zipFilesMap = new Map();
                        const slides = [];
                        for (const [entryPath, entry] of Object.entries(zip.files)) {
                            if (entry.dir) {
                                continue;
                            }
                            zipFilesMap.set(entryPath.toLowerCase(), entry);
                            const match = entryPath.match(/^ppt\/slides\/slide(\d+)\.xml$/i);
                            if (match) {
                                slides.push({ num: parseInt(match[1], 10), entry });
                            }
                        }

                        slides.sort((a, b) => a.num - b.num);

                        if (slides.length === 0) {
                            throw new Error('La presentación no contiene diapositivas legibles o está protegida con contraseña.');
                        }

                        const deckEl = document.createElement('div');
                        deckEl.className = 'sdr-pptx-deck';

                        const noticeBar = document.createElement('div');
                        noticeBar.className = 'sdr-pptx-notice d-flex flex-wrap align-items-center justify-content-between gap-2';

                        const noticeText = document.createElement('span');
                        noticeText.className = 'small';
                        noticeText.textContent = `Vista previa rápida (${slides.length} ${slides.length === 1 ? 'diapositiva' : 'diapositivas'}). Descarga el archivo para ver el diseño original completo.`;
                        noticeBar.appendChild(noticeText);

                        if (downloadUrl) {
                            const dlBtn = document.createElement('a');
                            dlBtn.href = downloadUrl;
                            dlBtn.className = 'btn btn-sm btn-outline-primary';
                            dlBtn.textContent = 'Descargar';
                            noticeBar.appendChild(dlBtn);
                        }

                        deckEl.appendChild(noticeBar);

                        const parser = new DOMParser();
                        const totalSlides = slides.length;

                        for (let idx = 0; idx < totalSlides; idx++) {
                            if (signal && signal.aborted) {
                                cleanup();
                                return cleanup;
                            }

                            const slideMeta = slides[idx];
                            const slideXml = await slideMeta.entry.async('string');
                            const slideDoc = parser.parseFromString(slideXml, 'application/xml');
                            if (slideDoc.querySelector('parsererror')) {
                                continue;
                            }

                            const blocks = extractSlideBlocks(slideDoc);
                            const images = await extractSlideImages(zipFilesMap, slideMeta.num, slideDoc, createdBlobUrls);

                            const card = document.createElement('article');
                            card.className = 'sdr-pptx-slide-card';

                            const header = document.createElement('div');
                            header.className = 'sdr-pptx-slide-header';

                            const badge = document.createElement('span');
                            badge.className = 'ta-badge ta-badge-brand';
                            badge.textContent = `Diapositiva ${idx + 1} de ${totalSlides}`;
                            header.appendChild(badge);

                            card.appendChild(header);

                            const canvas = document.createElement('div');
                            canvas.className = 'sdr-pptx-slide-canvas';

                            if (blocks.length === 0 && images.length === 0) {
                                const emptyNote = document.createElement('p');
                                emptyNote.className = 'small mb-0 fst-italic';
                                emptyNote.style.color = 'var(--ta-text-muted)';
                                emptyNote.textContent = 'Diapositiva sin texto ni imágenes extraíbles en vista rápida.';
                                canvas.appendChild(emptyNote);
                            } else {
                                if (blocks.length > 0) {
                                    const textCol = document.createElement('div');
                                    textCol.className = 'sdr-pptx-slide-text';

                                    let currentList = null;
                                    const flushList = () => {
                                        if (currentList) {
                                            textCol.appendChild(currentList);
                                            currentList = null;
                                        }
                                    };

                                    for (const block of blocks) {
                                        if (block.kind === 'title') {
                                            flushList();
                                            const h3 = document.createElement('h3');
                                            h3.className = 'sdr-pptx-slide-title';
                                            h3.textContent = block.text;
                                            textCol.appendChild(h3);
                                        } else if (block.kind === 'subtitle') {
                                            flushList();
                                            const pSub = document.createElement('p');
                                            pSub.className = 'sdr-pptx-slide-subtitle';
                                            pSub.textContent = block.text;
                                            textCol.appendChild(pSub);
                                        } else if (block.kind === 'bullet') {
                                            if (!currentList) {
                                                currentList = document.createElement('ul');
                                                currentList.className = 'sdr-pptx-slide-list';
                                            }
                                            const li = document.createElement('li');
                                            if (block.level > 0) {
                                                li.style.marginLeft = `${block.level * 1.1}rem`;
                                            }
                                            li.textContent = block.text;
                                            currentList.appendChild(li);
                                        } else {
                                            flushList();
                                            const p = document.createElement('p');
                                            p.className = 'sdr-pptx-slide-paragraph';
                                            p.textContent = block.text;
                                            textCol.appendChild(p);
                                        }
                                    }

                                    flushList();
                                    canvas.appendChild(textCol);
                                }

                                if (images.length > 0) {
                                    const mediaGrid = document.createElement('div');
                                    mediaGrid.className = 'sdr-pptx-slide-media';

                                    for (const imgUrl of images) {
                                        const img = document.createElement('img');
                                        img.src = imgUrl;
                                        img.alt = `Imagen de diapositiva ${idx + 1}`;
                                        img.loading = 'lazy';
                                        mediaGrid.appendChild(img);
                                    }

                                    canvas.appendChild(mediaGrid);
                                }
                            }

                            card.appendChild(canvas);
                            deckEl.appendChild(card);
                        }

                        if (signal && signal.aborted) {
                            cleanup();
                            return cleanup;
                        }

                        container.innerHTML = '';
                        container.appendChild(deckEl);
                    } catch (err) {
                        cleanup();
                        if (err && err.name === 'AbortError') {
                            return cleanup;
                        }
                        if (typeof onFallback === 'function') {
                            onFallback(err);
                        } else {
                            container.innerHTML = '<p class="small text-danger mb-0 text-center py-4">No fue posible previsualizar esta presentación (archivo dañado o protegido con contraseña). Descárgala para abrirla localmente.</p>';
                        }
                    }

                    return cleanup;
                };
            })();
        </script>
    @endpush
@endonce
