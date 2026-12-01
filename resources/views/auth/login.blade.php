@extends('layouts.guest')

@section('title', 'Iniciar sesión')
@section('auth-title', 'Iniciar sesión')
@section('auth-subtitle', 'Ingresa tus credenciales corporativas para acceder.')

@section('content')
    <form method="POST" action="{{ route('login') }}" novalidate>
        @csrf

        <div class="mb-3">
            <label for="email" class="form-label">Correo electrónico</label>
            <input id="email"
                   type="email"
                   name="email"
                   value="{{ old('email') }}"
                   class="form-control @error('email') is-invalid @enderror"
                   placeholder="usuario@empresa.cl"
                   required
                   autofocus
                   autocomplete="username">
        </div>

        <div class="mb-3" x-data="{ showPassword: false }">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <label for="password" class="form-label mb-0">Contraseña</label>
                @if (\Illuminate\Support\Facades\Route::has('password.request'))
                    <a href="{{ route('password.request') }}" class="small fw-medium">
                        ¿Olvidaste tu contraseña?
                    </a>
                @endif
            </div>
            <div class="position-relative">
                <input id="password"
                       type="password"
                       :type="showPassword ? 'text' : 'password'"
                       name="password"
                       class="form-control @error('password') is-invalid @enderror"
                       style="padding-right: @error('password') 4.5rem @else 2.85rem @enderror;@error('password') background-position: right 2.75rem center;@enderror"
                       placeholder="••••••••"
                       required
                       autocomplete="current-password">
                <button type="button"
                        class="btn btn-link position-absolute top-50 end-0 translate-middle-y d-inline-flex align-items-center justify-content-center border-0 bg-transparent text-decoration-none shadow-none px-2 me-1"
                        style="color: var(--ta-text-muted); cursor: pointer; z-index: 4; width: 2.25rem; height: 2.25rem;"
                        x-on:click="showPassword = !showPassword"
                        :aria-label="showPassword ? 'Ocultar contraseña' : 'Mostrar contraseña'"
                        :aria-pressed="showPassword.toString()"
                        :title="showPassword ? 'Ocultar contraseña' : 'Mostrar contraseña'">
                    <span x-show="!showPassword" style="line-height: 0;">
                        <i data-lucide="eye" class="ta-icon-sm" aria-hidden="true"></i>
                    </span>
                    <span x-show="showPassword" style="display: none; line-height: 0;">
                        <i data-lucide="eye-off" class="ta-icon-sm" aria-hidden="true"></i>
                    </span>
                </button>
            </div>
        </div>

        <div class="mb-4 form-check">
            <input id="remember"
                   type="checkbox"
                   name="remember"
                   class="form-check-input"
                   {{ old('remember') ? 'checked' : '' }}>
            <label for="remember" class="form-check-label small" style="color: var(--ta-text-muted);">
                Mantener sesión iniciada
            </label>
        </div>

        <button type="submit" class="btn btn-primary w-100">
            <i data-lucide="log-in" class="ta-icon-sm"></i>
            <span>Ingresar al sistema</span>
        </button>
    </form>
@endsection
