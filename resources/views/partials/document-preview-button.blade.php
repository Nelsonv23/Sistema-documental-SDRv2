@php
    $previewType = $storage->previewType($doc->extension);
    $canOpenTab = $storage->isPreviewable($doc->extension);
    $previewUrl = $storage->isDocx($doc->extension)
        ? route('documents.preview', ['document' => $doc, 'viewer' => 'mammoth'])
        : route('documents.preview', $doc);
@endphp

@if ($storage->isModalPreviewable($doc->extension))
    <button type="button"
            class="btn btn-sm btn-outline-primary js-sdr-preview-trigger"
            data-doc-name="{{ $doc->name }}"
            data-doc-extension="{{ strtoupper($doc->extension ?: 'ARCHIVO') }}"
            data-doc-size="{{ $storage->formatSize($doc->currentVersion?->size ?? 0) }}"
            data-doc-author="{{ $doc->creator?->name ?? 'Sistema' }}"
            data-preview-type="{{ $previewType }}"
            data-preview-url="{{ $previewUrl }}"
            data-download-url="{{ route('documents.download', $doc) }}"
            data-detail-url="{{ route('documents.show', $doc) }}"
            data-can-open-tab="{{ $canOpenTab ? '1' : '0' }}">
        <i data-lucide="eye" class="ta-icon-xs"></i>
        <span>Ver</span>
    </button>
@endif
