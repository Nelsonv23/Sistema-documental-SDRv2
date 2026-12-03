@extends('layouts.app')

@section('title', 'Mi Perfil')

@section('breadcrumbs')
    <li><a href="{{ route('home') }}">Inicio</a></li>
    <li><i data-lucide="chevron-right" class="ta-icon-xs"></i></li>
    <li class="active" aria-current="page">Mi Perfil</li>
@endsection

@section('page-title', 'Mi Perfil')
@section('page-subtitle', 'Administra tu información personal, foto de perfil y contraseña de acceso.')

@section('content')
    @php
        $assignedRole = $user->getRoleNames()->first() ?? 'Sin rol';
        $avatarVersion = $user->updated_at?->timestamp ?? time();
        $areasCount = $authorizedAreas->count();
    @endphp

    <div class="sdr-profile-shell w-100 d-flex flex-column gap-4">
        {{-- Nivel 1: Identidad y Seguridad (12 columnas alineadas en altura en desktop) --}}
        <div class="row g-4 align-items-stretch">
            {{-- Columna Izquierda (7 cols): Información de la cuenta + Actualizar contraseña --}}
            <div class="col-12 col-lg-7 d-flex flex-column gap-4">
                {{-- Tarjeta 1: Información de la cuenta --}}
                <div class="ta-card">
                    <div class="ta-card-header">
                        <h2 class="ta-card-title">Información de la cuenta</h2>
                        <p class="ta-card-subtitle">
                            Actualiza tu nombre visible en documentos, comentarios y registros de auditoría.
                        </p>
                    </div>

                    <form method="POST" action="{{ route('profile.update') }}">
                        @csrf
                        @method('PATCH')

                        <div class="ta-card-body">
                            @if ($errors->has('name'))
                                <div class="alert alert-danger border-0 small py-2 mb-3" role="alert">
                                    {{ $errors->first('name') }}
                                </div>
                            @endif

                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label for="name" class="form-label">Nombre completo</label>
                                    <input id="name"
                                           type="text"
                                           name="name"
                                           value="{{ old('name', $user->name) }}"
                                           class="form-control @error('name') is-invalid @enderror"
                                           placeholder="Tu nombre y apellido"
                                           required>
                                </div>

                                <div class="col-md-6">
                                    <label for="email" class="form-label">Correo electrónico</label>
                                    <input id="email"
                                           type="email"
                                           value="{{ $user->email }}"
                                           class="form-control"
                                           readonly
                                           disabled>
                                </div>

                                <div class="col-md-6">
                                    <label for="role_readonly" class="form-label">Rol asignado</label>
                                    <input id="role_readonly"
                                           type="text"
                                           value="{{ $assignedRole }}"
                                           class="form-control"
                                           readonly
                                           disabled>
                                </div>

                                <div class="col-md-6">
                                    <label for="last_login_readonly" class="form-label">Último acceso</label>
                                    <input id="last_login_readonly"
                                           type="text"
                                           value="{{ $user->last_login_at ? $user->last_login_at->format('d/m/Y H:i') : 'Sin ingresos previos' }}"
                                           class="form-control"
                                           readonly
                                           disabled>
                                </div>
                            </div>
                        </div>

                        <div class="ta-card-footer">
                            <button type="submit" class="btn btn-primary">
                                <i data-lucide="save" class="ta-icon-sm"></i>
                                <span>Guardar cambios</span>
                            </button>
                        </div>
                    </form>
                </div>

                {{-- Tarjeta 2: Actualizar contraseña (flex-grow-1 para nivelar su borde inferior con Foto de perfil) --}}
                <div class="ta-card flex-grow-1 d-flex flex-column">
                    <div class="ta-card-header">
                        <h2 class="ta-card-title">Actualizar contraseña</h2>
                        <p class="ta-card-subtitle">
                            Por seguridad confirma tu contraseña actual antes de definir una nueva clave.
                        </p>
                    </div>

                    <form method="POST" action="{{ route('profile.password.update') }}" class="d-flex flex-column flex-grow-1">
                        @csrf
                        @method('PUT')

                        <div class="ta-card-body flex-grow-1">
                            @if ($errors->updatePassword->any())
                                <div class="alert alert-danger border-0 small py-2 mb-3" role="alert">
                                    <ul class="mb-0 ps-3">
                                        @foreach ($errors->updatePassword->all() as $error)
                                            <li>{{ $error }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif

                            <div class="row g-3">
                                <div class="col-12">
                                    <label for="current_password" class="form-label">Contraseña actual</label>
                                    <input id="current_password"
                                           type="password"
                                           name="current_password"
                                           class="form-control @if($errors->updatePassword->has('current_password')) is-invalid @endif"
                                           placeholder="Ingresa tu contraseña actual"
                                           autocomplete="current-password"
                                           required>
                                </div>

                                <div class="col-md-6">
                                    <label for="password" class="form-label">Nueva contraseña</label>
                                    <input id="password"
                                           type="password"
                                           name="password"
                                           class="form-control @if($errors->updatePassword->has('password')) is-invalid @endif"
                                           placeholder="Mínimo 8 caracteres"
                                           autocomplete="new-password"
                                           required>
                                </div>

                                <div class="col-md-6">
                                    <label for="password_confirmation" class="form-label">Confirmar nueva contraseña</label>
                                    <input id="password_confirmation"
                                           type="password"
                                           name="password_confirmation"
                                           class="form-control"
                                           placeholder="Repite la nueva contraseña"
                                           autocomplete="new-password"
                                           required>
                                </div>
                            </div>
                        </div>

                        <div class="ta-card-footer">
                            <button type="submit" class="btn btn-primary">
                                <i data-lucide="key-round" class="ta-icon-sm"></i>
                                <span>Actualizar contraseña</span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            {{-- Columna Derecha (5 cols): Tarjeta única Foto de perfil --}}
            <div class="col-12 col-lg-5 d-flex flex-column">
                <div class="ta-card h-100 d-flex flex-column">
                    <div class="ta-card-header">
                        <h2 class="ta-card-title">Foto de perfil</h2>
                        <p class="ta-card-subtitle">
                            Personaliza tu avatar corporativo. Tu imagen se resguarda en almacenamiento privado.
                        </p>
                    </div>

                    <div class="ta-card-body d-flex flex-column justify-content-between flex-grow-1 gap-4">
                        <div>
                            @if ($errors->has('avatar'))
                                <div class="alert alert-danger border-0 small py-2 mb-3" role="alert">
                                    {{ $errors->first('avatar') }}
                                </div>
                            @endif

                            {{-- Fila resumen del usuario --}}
                            <div class="d-flex align-items-center gap-3 pb-3" style="border-bottom: 1px solid var(--ta-border-divider);">
                                <img src="{{ route('users.avatar', $user) }}?v={{ $avatarVersion }}"
                                     alt="{{ $user->name }}"
                                     class="rounded-circle flex-shrink-0"
                                     style="width: 64px; height: 64px; object-fit: cover; border: 2px solid var(--ta-border-light);">
                                <div class="min-w-0">
                                    <div class="fw-semibold text-truncate" style="color: var(--ta-text-primary); font-size: 0.95rem;">
                                        {{ $user->name }}
                                    </div>
                                    <div class="mt-1">
                                        <span class="ta-badge ta-badge-brand">{{ $assignedRole }}</span>
                                    </div>
                                    <div class="small mt-1 text-truncate" style="color: var(--ta-text-muted);">
                                        {{ $user->email }}
                                    </div>
                                </div>
                            </div>
                        </div>

                        <form method="POST"
                              action="{{ route('profile.avatar.update') }}"
                              enctype="multipart/form-data"
                              class="d-flex flex-column flex-grow-1 justify-content-between gap-3"
                              x-data="{ hasFile: false, clientError: '' }"
                              x-on:submit="if (!hasFile) { $event.preventDefault(); clientError = 'Selecciona una imagen válida antes de subirla.'; }">
                            @csrf

                            <div class="ta-dropzone sdr-dropzone-compact my-auto">
                                <div class="ta-empty-state__icon mx-auto mb-2" style="width: 40px; height: 40px;">
                                    <i data-lucide="image-plus" class="ta-icon-sm"></i>
                                </div>
                                <label for="avatar" class="form-label d-block mb-2">Seleccionar nueva imagen</label>
                                <input id="avatar"
                                       type="file"
                                       name="avatar"
                                       accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                                       class="form-control @error('avatar') is-invalid @enderror"
                                       x-on:change="hasFile = $event.target.files.length > 0 && $event.target.files[0].size > 0; clientError = ($event.target.files.length > 0 && $event.target.files[0].size === 0) ? 'El archivo seleccionado está vacío (0 bytes).' : '';"
                                       required>
                                <div class="form-text mt-2">JPG, PNG o WebP · Máx. 2 MB</div>
                                <div class="text-danger small mt-1" x-show="clientError" x-text="clientError" x-cloak></div>
                            </div>

                            <button type="submit" class="btn btn-primary w-100" x-bind:disabled="!hasFile">
                                <i data-lucide="upload" class="ta-icon-sm"></i>
                                <span>Subir foto</span>
                            </button>
                        </form>
                    </div>

                    @if ($user->avatar_path)
                        <div class="ta-card-footer justify-content-between">
                            <span class="small" style="color: var(--ta-text-muted);">Foto personalizada activa</span>
                            <form method="POST" action="{{ route('profile.avatar.destroy') }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-outline-danger">
                                    <i data-lucide="trash-2" class="ta-icon-xs"></i>
                                    <span>Eliminar foto actual</span>
                                </button>
                            </form>
                        </div>
                    @endif
                </div>
            </div>
        </div>

        {{-- Nivel 2: Gobernanza y Acceso Efectivo (ancho completo) --}}
        <div class="row g-4">
            <div class="col-12">
                <div class="ta-card">
                    <div class="ta-card-header d-flex flex-wrap justify-content-between align-items-center gap-3">
                        <div>
                            <h2 class="ta-card-title">Áreas Autorizadas y Permisos Efectivos</h2>
                            <p class="ta-card-subtitle">
                                Resumen de alcance documental y capacidades asignadas a tu rol en SDR.
                            </p>
                        </div>
                        <span class="ta-badge ta-badge-info">
                            {{ $areasCount }} {{ $areasCount === 1 ? 'área habilitada' : 'áreas habilitadas' }}
                        </span>
                    </div>

                    <div class="ta-card-body">
                        <div class="row g-4">
                            {{-- Sub-bloque Izquierdo (7 cols): Áreas SGI Habilitadas --}}
                            <div class="col-12 col-lg-7" x-data="{ showAllAreas: false }">
                                <div class="d-flex align-items-center gap-2 mb-3">
                                    <i data-lucide="folder-check" class="ta-icon-sm" style="color: var(--ta-brand-500);"></i>
                                    <h3 class="h6 mb-0 fw-semibold" style="color: var(--ta-text-primary);">Áreas SGI Habilitadas</h3>
                                </div>

                                @if ($authorizedAreas->isEmpty())
                                    <div class="sdr-privilege-row">
                                        <span class="small" style="color: var(--ta-text-muted);">Sin áreas asignadas</span>
                                    </div>
                                @else
                                    <div class="row g-2">
                                        @foreach ($authorizedAreas as $area)
                                            <div class="col-12 col-sm-6"
                                                 @if ($loop->index >= 6) x-show="showAllAreas" x-cloak @endif>
                                                <div class="sdr-area-access-pill" title="{{ $area->name }}">
                                                    <i data-lucide="check" class="ta-icon-xs flex-shrink-0"></i>
                                                    <span class="text-truncate">{{ $area->name }}</span>
                                                </div>
                                            </div>
                                        @endforeach
                                    </div>

                                    @if ($areasCount > 6)
                                        <div class="mt-3">
                                            <button type="button"
                                                    class="btn btn-sm btn-link p-0 fw-medium text-decoration-none"
                                                    style="color: var(--ta-brand-500); font-size: 0.8125rem;"
                                                    x-on:click="showAllAreas = !showAllAreas"
                                                    x-text="showAllAreas ? 'Mostrar menos' : 'Ver todas las áreas (+{{ $areasCount - 6 }})'">
                                                Ver todas las áreas (+{{ $areasCount - 6 }})
                                            </button>
                                        </div>
                                    @endif
                                @endif
                            </div>

                            {{-- Sub-bloque Derecho (5 cols): Privilegios Operativos --}}
                            <div class="col-12 col-lg-5 sdr-governance-divider">
                                <div class="d-flex align-items-center gap-2 mb-3">
                                    <i data-lucide="shield-check" class="ta-icon-sm" style="color: var(--ta-brand-500);"></i>
                                    <h3 class="h6 mb-0 fw-semibold" style="color: var(--ta-text-primary);">Privilegios Operativos</h3>
                                </div>

                                <div class="d-flex flex-column gap-2">
                                    @foreach ($rolePrivileges as $privilege)
                                        <div class="sdr-privilege-row">
                                            <span class="small fw-medium" style="color: var(--ta-text-primary);">
                                                {{ $privilege['label'] }}
                                            </span>
                                            @if ($privilege['granted'])
                                                <span class="ta-badge ta-badge-success flex-shrink-0">ACTIVO</span>
                                            @else
                                                <span class="ta-badge ta-badge-neutral flex-shrink-0" style="color: var(--ta-text-muted);">NO ASIGNADO</span>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
