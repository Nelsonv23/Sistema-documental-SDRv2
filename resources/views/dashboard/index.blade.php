@extends('layouts.app')

@section('title', 'Inicio')

@section('breadcrumbs')
    <li class="active" aria-current="page">Inicio</li>
@endsection

@section('page-title')
    <span class="d-inline-flex flex-wrap align-items-center gap-2">
        <span>Bienvenido/a, {{ $user->name }}</span>
        <span class="ta-badge ta-badge-brand">{{ $primaryRole }}</span>
    </span>
@endsection

@section('page-subtitle', 'Panel ejecutivo · Resumen operativo de tu espacio documental corporativo.')

@section('page-actions')
    <a href="{{ route('documents.search') }}" class="btn btn-outline-secondary">
        <i data-lucide="search" class="ta-icon-sm"></i>
        <span>Buscar documentos</span>
    </a>
    <a href="{{ route('folders.index') }}" class="btn btn-primary">
        <i data-lucide="folder-open" class="ta-icon-sm"></i>
        <span>Ir al Explorador</span>
    </a>
@endsection

@section('content')
    {{-- 4 KPI Cards adaptadas por rol --}}
    <div class="row g-3 mb-4">
        @if ($isAdmin)
            @php
                $storageBarColor = match ($adminMetrics['storageStatus']) {
                    'danger' => '#dc2626',
                    'warning' => '#d97706',
                    default => '#465FFF',
                };
                $storageBadgeClass = match ($adminMetrics['storageStatus']) {
                    'danger' => 'ta-badge-danger',
                    'warning' => 'ta-badge-warning',
                    default => 'ta-badge-success',
                };
            @endphp

            {{-- Admin KPI 1: Documentos activos y cuota de hosting --}}
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="ta-card ta-kpi-card h-100">
                    <div class="ta-card-body d-flex flex-column justify-content-between h-100">
                        <div>
                            <div class="d-flex align-items-start justify-content-between gap-2">
                                <div>
                                    <div class="small fw-medium" style="color: var(--ta-text-muted);">Documentos activos</div>
                                    <div class="mt-1 fw-semibold" style="font-size: 1.65rem; color: var(--ta-text-primary); line-height: 1.2;">
                                        {{ $adminMetrics['activeDocumentsCount'] }}
                                    </div>
                                </div>
                                <span class="ta-stat-icon ta-stat-icon--brand">
                                    <i data-lucide="hard-drive" class="ta-icon"></i>
                                </span>
                            </div>

                            <div class="mt-3">
                                <div class="d-flex justify-content-between align-items-center mb-1" style="font-size: 0.75rem;">
                                    <span style="color: var(--ta-text-muted);">Ocupación hosting ({{ $adminMetrics['quotaFormatted'] }})</span>
                                    <span class="ta-badge {{ $storageBadgeClass }}">{{ $adminMetrics['usagePercent'] }}%</span>
                                </div>
                                <div class="progress" style="height: 8px; border-radius: 999px; background-color: var(--sdr-border-color);">
                                    <div class="progress-bar"
                                         role="progressbar"
                                         style="width: {{ $adminMetrics['usagePercent'] }}%; background-color: {{ $storageBarColor }}; border-radius: 999px;"
                                         aria-valuenow="{{ $adminMetrics['usagePercent'] }}"
                                         aria-valuemin="0"
                                         aria-valuemax="100"></div>
                                </div>
                            </div>
                        </div>

                        <div class="mt-3 pt-2 small" style="border-top: 1px solid var(--ta-border-divider); color: var(--ta-text-muted);">
                            <div>{{ $adminMetrics['usedFormatted'] }} usados &middot; {{ $adminMetrics['availableFormatted'] }} disponibles</div>
                            @if ($adminMetrics['storageStatus'] === 'danger')
                                <div class="mt-1 fw-semibold" style="color: var(--ta-danger-text);">
                                    Alerta: supera el 90% de cuota, considera ampliar el almacenamiento.
                                </div>
                            @elseif ($adminMetrics['storageStatus'] === 'warning')
                                <div class="mt-1 fw-semibold" style="color: var(--ta-warning-text);">
                                    Atención: almacenamiento por encima del 75%.
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            </div>

            {{-- Admin KPI 2: Usuarios activos --}}
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="ta-card ta-kpi-card h-100">
                    <div class="ta-card-body d-flex flex-column justify-content-between h-100">
                        <div class="d-flex align-items-start justify-content-between gap-2">
                            <div>
                                <div class="small fw-medium" style="color: var(--ta-text-muted);">Usuarios activos</div>
                                <div class="mt-1 fw-semibold" style="font-size: 1.65rem; color: var(--ta-text-primary); line-height: 1.2;">
                                    {{ $adminMetrics['activeUsersCount'] }}
                                </div>
                            </div>
                            <span class="ta-stat-icon ta-stat-icon--brand">
                                <i data-lucide="users" class="ta-icon"></i>
                            </span>
                        </div>
                        <div class="mt-3 pt-2 small d-flex align-items-center justify-content-between gap-2" style="border-top: 1px solid var(--ta-border-divider); color: var(--ta-text-muted);">
                            <span>{{ $adminMetrics['inactiveUsersCount'] }} desactivados</span>
                            <a href="{{ route('admin.users.index') }}" class="fw-medium">Gestionar →</a>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Admin KPI 3: Seguridad (24h) --}}
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="ta-card ta-kpi-card h-100">
                    <div class="ta-card-body d-flex flex-column justify-content-between h-100">
                        <div class="d-flex align-items-start justify-content-between gap-2">
                            <div>
                                <div class="small fw-medium" style="color: var(--ta-text-muted);">Seguridad (24h)</div>
                                <div class="mt-1 fw-semibold" style="font-size: 1.65rem; color: var(--ta-text-primary); line-height: 1.2;">
                                    {{ $adminMetrics['securityEvents24h'] }}
                                </div>
                            </div>
                            <span class="ta-stat-icon ta-stat-icon--brand">
                                <i data-lucide="shield-check" class="ta-icon"></i>
                            </span>
                        </div>
                        <div class="mt-3 pt-2 small d-flex align-items-center justify-content-between gap-2" style="border-top: 1px solid var(--ta-border-divider);">
                            <span class="ta-badge {{ $adminMetrics['failedLogins24h'] > 0 ? 'ta-badge-danger' : 'ta-badge-neutral' }}">
                                {{ $adminMetrics['failedLogins24h'] }} {{ $adminMetrics['failedLogins24h'] === 1 ? 'fallido' : 'fallidos' }}
                            </span>
                            <a href="{{ route('admin.audit-logs.index') }}" class="fw-medium">Ver auditoría →</a>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Admin KPI 4: En Papelera --}}
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="ta-card ta-kpi-card h-100">
                    <div class="ta-card-body d-flex flex-column justify-content-between h-100">
                        <div class="d-flex align-items-start justify-content-between gap-2">
                            <div>
                                <div class="small fw-medium" style="color: var(--ta-text-muted);">En Papelera</div>
                                <div class="mt-1 fw-semibold" style="font-size: 1.65rem; color: var(--ta-text-primary); line-height: 1.2;">
                                    {{ $adminMetrics['trashedCount'] }}
                                </div>
                            </div>
                            <span class="ta-stat-icon ta-stat-icon--brand">
                                <i data-lucide="trash-2" class="ta-icon"></i>
                            </span>
                        </div>
                        <div class="mt-3 pt-2 small d-flex align-items-center justify-content-between gap-2" style="border-top: 1px solid var(--ta-border-divider); color: var(--ta-text-muted);">
                            <span>{{ $adminMetrics['trashedFormatted'] }} retenidos</span>
                            <a href="{{ route('admin.trash.index') }}" class="fw-medium">Papelera →</a>
                        </div>
                    </div>
                </div>
            </div>
        @elseif ($isJefatura)
            {{-- Jefatura KPI 1: Carpetas autorizadas --}}
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="ta-card ta-kpi-card h-100">
                    <div class="ta-card-body d-flex flex-column justify-content-between h-100">
                        <div class="d-flex align-items-start justify-content-between gap-2">
                            <div>
                                <div class="small fw-medium" style="color: var(--ta-text-muted);">Carpetas autorizadas</div>
                                <div class="mt-1 fw-semibold" style="font-size: 1.65rem; color: var(--ta-text-primary); line-height: 1.2;">
                                    {{ $teamMetrics['accessibleFoldersCount'] }}
                                </div>
                            </div>
                            <span class="ta-stat-icon ta-stat-icon--brand">
                                <i data-lucide="folder-check" class="ta-icon"></i>
                            </span>
                        </div>
                        <div class="mt-3 pt-2 small" style="border-top: 1px solid var(--ta-border-divider);">
                            <a href="{{ route('folders.index') }}" class="fw-medium">Explorar carpetas →</a>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Jefatura KPI 2: Novedades (7 días) --}}
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="ta-card ta-kpi-card h-100">
                    <div class="ta-card-body d-flex flex-column justify-content-between h-100">
                        <div class="d-flex align-items-start justify-content-between gap-2">
                            <div>
                                <div class="small fw-medium" style="color: var(--ta-text-muted);">Documentos recientes (7 días)</div>
                                <div class="mt-1 fw-semibold" style="font-size: 1.65rem; color: var(--ta-text-primary); line-height: 1.2;">
                                    {{ $teamMetrics['recentDocumentsCount'] }}
                                </div>
                            </div>
                            <span class="ta-stat-icon ta-stat-icon--brand">
                                <i data-lucide="file-clock" class="ta-icon"></i>
                            </span>
                        </div>
                        <div class="mt-3 pt-2 small" style="border-top: 1px solid var(--ta-border-divider); color: var(--ta-text-muted);">
                            Subidos o actualizados en tus carpetas
                        </div>
                    </div>
                </div>
            </div>

            {{-- Jefatura KPI 3: Comentarios recientes (7 días) --}}
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="ta-card ta-kpi-card h-100">
                    <div class="ta-card-body d-flex flex-column justify-content-between h-100">
                        <div class="d-flex align-items-start justify-content-between gap-2">
                            <div>
                                <div class="small fw-medium" style="color: var(--ta-text-muted);">Comentarios recientes (7 días)</div>
                                <div class="mt-1 fw-semibold" style="font-size: 1.65rem; color: var(--ta-text-primary); line-height: 1.2;">
                                    {{ $teamMetrics['recentCommentsCount'] }}
                                </div>
                            </div>
                            <span class="ta-stat-icon ta-stat-icon--brand">
                                <i data-lucide="message-square" class="ta-icon"></i>
                            </span>
                        </div>
                        <div class="mt-3 pt-2 small" style="border-top: 1px solid var(--ta-border-divider); color: var(--ta-text-muted);">
                            Actividad en documentos autorizados
                        </div>
                    </div>
                </div>
            </div>

            {{-- Jefatura KPI 4: Notificaciones sin leer --}}
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="ta-card ta-kpi-card h-100">
                    <div class="ta-card-body d-flex flex-column justify-content-between h-100">
                        <div class="d-flex align-items-start justify-content-between gap-2">
                            <div>
                                <div class="small fw-medium" style="color: var(--ta-text-muted);">Notificaciones sin leer</div>
                                <div class="mt-1 fw-semibold" style="font-size: 1.65rem; color: var(--ta-text-primary); line-height: 1.2;">
                                    {{ $teamMetrics['unreadNotificationsCount'] }}
                                </div>
                            </div>
                            <span class="ta-stat-icon ta-stat-icon--brand">
                                <i data-lucide="bell" class="ta-icon"></i>
                            </span>
                        </div>
                        <div class="mt-3 pt-2 small" style="border-top: 1px solid var(--ta-border-divider);">
                            <a href="{{ route('notifications.index') }}" class="fw-medium">Revisar bandeja →</a>
                        </div>
                    </div>
                </div>
            </div>
        @else
            {{-- Colaborador KPI 1: Documentos disponibles --}}
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="ta-card ta-kpi-card h-100">
                    <div class="ta-card-body d-flex flex-column justify-content-between h-100">
                        <div class="d-flex align-items-start justify-content-between gap-2">
                            <div>
                                <div class="small fw-medium" style="color: var(--ta-text-muted);">Documentos disponibles</div>
                                <div class="mt-1 fw-semibold" style="font-size: 1.65rem; color: var(--ta-text-primary); line-height: 1.2;">
                                    {{ $teamMetrics['accessibleDocumentsCount'] }}
                                </div>
                            </div>
                            <span class="ta-stat-icon ta-stat-icon--brand">
                                <i data-lucide="files" class="ta-icon"></i>
                            </span>
                        </div>
                        <div class="mt-3 pt-2 small" style="border-top: 1px solid var(--ta-border-divider);">
                            <a href="{{ route('folders.index') }}" class="fw-medium">Ir a mis carpetas →</a>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Colaborador KPI 2: Novedades (7 días) --}}
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="ta-card ta-kpi-card h-100">
                    <div class="ta-card-body d-flex flex-column justify-content-between h-100">
                        <div class="d-flex align-items-start justify-content-between gap-2">
                            <div>
                                <div class="small fw-medium" style="color: var(--ta-text-muted);">Novedades (7 días)</div>
                                <div class="mt-1 fw-semibold" style="font-size: 1.65rem; color: var(--ta-text-primary); line-height: 1.2;">
                                    {{ $teamMetrics['recentDocumentsCount'] }}
                                </div>
                            </div>
                            <span class="ta-stat-icon ta-stat-icon--brand">
                                <i data-lucide="clock-3" class="ta-icon"></i>
                            </span>
                        </div>
                        <div class="mt-3 pt-2 small" style="border-top: 1px solid var(--ta-border-divider); color: var(--ta-text-muted);">
                            En tus carpetas autorizadas
                        </div>
                    </div>
                </div>
            </div>

            {{-- Colaborador KPI 3: Mis aportes (30 días) --}}
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="ta-card ta-kpi-card h-100">
                    <div class="ta-card-body d-flex flex-column justify-content-between h-100">
                        <div class="d-flex align-items-start justify-content-between gap-2">
                            <div>
                                <div class="small fw-medium" style="color: var(--ta-text-muted);">Mis aportes (30 días)</div>
                                <div class="mt-1 fw-semibold" style="font-size: 1.65rem; color: var(--ta-text-primary); line-height: 1.2;">
                                    {{ $teamMetrics['myContributionsCount'] }}
                                </div>
                            </div>
                            <span class="ta-stat-icon ta-stat-icon--brand">
                                <i data-lucide="file-up" class="ta-icon"></i>
                            </span>
                        </div>
                        <div class="mt-3 pt-2 small" style="border-top: 1px solid var(--ta-border-divider); color: var(--ta-text-muted);">
                            Subidos o actualizados por ti
                        </div>
                    </div>
                </div>
            </div>

            {{-- Colaborador KPI 4: Notificaciones sin leer --}}
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="ta-card ta-kpi-card h-100">
                    <div class="ta-card-body d-flex flex-column justify-content-between h-100">
                        <div class="d-flex align-items-start justify-content-between gap-2">
                            <div>
                                <div class="small fw-medium" style="color: var(--ta-text-muted);">Notificaciones sin leer</div>
                                <div class="mt-1 fw-semibold" style="font-size: 1.65rem; color: var(--ta-text-primary); line-height: 1.2;">
                                    {{ $teamMetrics['unreadNotificationsCount'] }}
                                </div>
                            </div>
                            <span class="ta-stat-icon ta-stat-icon--brand">
                                <i data-lucide="bell" class="ta-icon"></i>
                            </span>
                        </div>
                        <div class="mt-3 pt-2 small" style="border-top: 1px solid var(--ta-border-divider);">
                            <a href="{{ route('notifications.index') }}" class="fw-medium">Revisar bandeja →</a>
                        </div>
                    </div>
                </div>
            </div>
        @endif
    </div>

    {{-- Bloque inferior de 2 columnas: Distribución por formato + Documentos recientes autorizados --}}
    <div class="row g-3 g-md-4">
        {{-- Columna izquierda: Gráfico ligero HTML/CSS/SVG de distribución por formato --}}
        <div class="col-12 col-lg-5">
            <div class="ta-card h-100">
                <div class="ta-card-header d-flex justify-content-between align-items-center gap-2">
                    <div>
                        <h2 class="ta-card-title">Distribución por formato</h2>
                        <p class="ta-card-subtitle">Documentos activos en tus carpetas autorizadas.</p>
                    </div>
                    <span class="ta-badge ta-badge-neutral">{{ $formatDistribution['total'] }} total</span>
                </div>
                <div class="ta-card-body">
                    @if ($formatDistribution['total'] === 0)
                        <div class="ta-empty-state py-4">
                            <div class="ta-empty-state__icon">
                                <i data-lucide="pie-chart" class="ta-icon"></i>
                            </div>
                            <h5 class="mb-1">Sin documentos activos</h5>
                            <p class="small mb-0" style="color: var(--ta-text-muted);">
                                Sube archivos en tus carpetas autorizadas para visualizar la distribución por tipo.
                            </p>
                        </div>
                    @else
                        {{-- Barra segmentada SVG ligera --}}
                        <svg width="100%" height="14" class="mb-4" role="img" aria-label="Distribución de formatos" style="border-radius: 999px; overflow: hidden; background-color: var(--sdr-border-color);">
                            @php $offset = 0.0; @endphp
                            @foreach ($formatDistribution['items'] as $item)
                                @if ($item['percent'] > 0)
                                    <rect x="{{ $offset }}%"
                                          y="0"
                                          width="{{ $item['percent'] }}%"
                                          height="14"
                                          fill="{{ $item['color'] }}">
                                        <title>{{ $item['label'] }}: {{ $item['count'] }} ({{ $item['percent'] }}%)</title>
                                    </rect>
                                    @php $offset += $item['percent']; @endphp
                                @endif
                            @endforeach
                        </svg>

                        <div class="d-flex flex-column gap-3">
                            @foreach ($formatDistribution['items'] as $item)
                                <div>
                                    <div class="d-flex justify-content-between align-items-center mb-1 small">
                                        <span class="d-inline-flex align-items-center gap-2 fw-medium" style="color: var(--ta-text-primary);">
                                            <span class="{{ $item['class'] }}" style="width: 10px; height: 10px; border-radius: 3px; background-color: {{ $item['color'] }}; display: inline-block;"></span>
                                            <span>{{ $item['label'] }}</span>
                                        </span>
                                        <span style="color: var(--ta-text-muted);">
                                            <strong style="color: var(--ta-text-primary);">{{ $item['count'] }}</strong> ({{ $item['percent'] }}%)
                                        </span>
                                    </div>
                                    <div class="progress" style="height: 6px; border-radius: 999px; background-color: var(--sdr-surface-subtle);">
                                        <div class="progress-bar {{ $item['class'] }}"
                                             style="width: {{ $item['percent'] }}%; background-color: {{ $item['color'] }}; border-radius: 999px;"></div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
        </div>

        {{-- Columna derecha: Últimos 5 documentos activos autorizados con botón rápido Ver --}}
        <div class="col-12 col-lg-7">
            <div class="ta-card h-100">
                <div class="ta-card-header d-flex justify-content-between align-items-center gap-2">
                    <div>
                        <h2 class="ta-card-title">Documentos recientes autorizados</h2>
                        <p class="ta-card-subtitle">Últimos 5 archivos incorporados o actualizados a los que tienes acceso.</p>
                    </div>
                    <a href="{{ route('folders.index') }}" class="btn btn-sm btn-outline-secondary">
                        Explorar todos
                    </a>
                </div>

                @if ($recentDocuments->isEmpty())
                    <div class="ta-empty-state py-4">
                        <div class="ta-empty-state__icon">
                            <i data-lucide="file-text" class="ta-icon"></i>
                        </div>
                        <h5 class="mb-1">Sin actividad reciente</h5>
                        <p class="small mb-0" style="color: var(--ta-text-muted);">
                            Aún no existen documentos activos disponibles en tus carpetas autorizadas.
                        </p>
                    </div>
                @else
                    <div class="table-responsive">
                        <table class="table ta-table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Documento</th>
                                    <th>Carpeta</th>
                                    <th>Actualizado</th>
                                    <th class="text-end">Acción</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($recentDocuments as $doc)
                                    <tr>
                                        <td>
                                            <a href="{{ route('documents.show', $doc) }}"
                                               class="fw-medium d-inline-flex align-items-center gap-2"
                                               style="color: var(--ta-text-primary);">
                                                <i data-lucide="file-text" class="ta-icon-sm" style="color: var(--ta-brand-500);"></i>
                                                <span>{{ $doc->name }}</span>
                                            </a>
                                        </td>
                                        <td>
                                            @if ($doc->folder)
                                                <a href="{{ route('folders.show', $doc->folder) }}" class="ta-badge ta-badge-neutral text-decoration-none">
                                                    {{ $doc->folder->name }}
                                                </a>
                                            @endif
                                        </td>
                                        <td class="text-nowrap small" style="color: var(--ta-text-muted);">
                                            {{ $doc->updated_at?->diffForHumans() }}
                                        </td>
                                        <td class="text-end">
                                            <div class="d-inline-flex align-items-center gap-1">
                                                @include('partials.document-preview-button', ['doc' => $doc, 'storage' => $storage])
                                                <a href="{{ route('documents.download', $doc) }}"
                                                   class="btn btn-sm btn-outline-secondary"
                                                   title="Descargar archivo">
                                                    <i data-lucide="download" class="ta-icon-xs"></i>
                                                </a>
                                            </div>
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

    @include('partials.document-preview-modal')
@endsection
