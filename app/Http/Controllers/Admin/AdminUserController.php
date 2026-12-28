<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FolderPermission;
use App\Models\Notification;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class AdminUserController extends Controller
{
    public const AVAILABLE_ROLES = [
        'Administrador',
        'Jefatura',
        'Colaborador',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): View
    {
        $search = trim((string) $request->string('q'));
        $roleFilter = trim((string) $request->string('role'));
        $statusFilter = trim((string) $request->string('status'));

        $users = User::query()
            ->with('roles')
            ->search($search)
            ->when($roleFilter !== '' && in_array($roleFilter, self::AVAILABLE_ROLES, true), function ($query) use ($roleFilter): void {
                $query->role($roleFilter);
            })
            ->when($statusFilter === 'active', fn ($query) => $query->where('is_active', true))
            ->when($statusFilter === 'inactive', fn ($query) => $query->where('is_active', false))
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString();

        $activeAdminsCount = User::query()
            ->active()
            ->role('Administrador')
            ->count();

        return view('admin.users.index', [
            'users' => $users,
            'roles' => self::AVAILABLE_ROLES,
            'activeAdminsCount' => $activeAdminsCount,
            'filters' => [
                'q' => $search,
                'role' => $roleFilter,
                'status' => $statusFilter,
            ],
        ]);
    }

    public function create(): View
    {
        return view('admin.users.create', [
            'roles' => self::AVAILABLE_ROLES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge([
            'email' => Str::lower(trim((string) $request->input('email'))),
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::min(8), 'confirmed'],
            'role' => ['required', 'string', Rule::in(self::AVAILABLE_ROLES)],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $isActive = $request->has('is_active') ? $request->boolean('is_active') : true;

        $user = DB::transaction(function () use ($validated, $isActive): User {
            $created = User::create([
                'name' => trim($validated['name']),
                'email' => $validated['email'],
                'password' => $validated['password'],
                'is_active' => $isActive,
                'email_verified_at' => now(),
            ]);

            $created->syncRoles([$validated['role']]);

            return $created;
        });

        $this->audit->log('user.created', $user, [
            'role' => $validated['role'],
            'is_active' => $isActive,
        ], $request->user());

        return redirect()
            ->route('admin.users.index')
            ->with('status', "Usuario {$user->name} creado con el rol {$validated['role']}.");
    }

    public function edit(User $user): View
    {
        return view('admin.users.edit', [
            'editedUser' => $user->loadMissing('roles'),
        ]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $this->protectMasterAdmin($request, $user);

        $request->merge([
            'email' => Str::lower(trim((string) $request->input('email'))),
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'password' => ['nullable', 'string', Password::min(8), 'confirmed'],
        ]);

        $newName = trim($validated['name']);
        $newEmail = $validated['email'];
        $newPassword = $validated['password'] ?? null;

        $previousName = $user->name;
        $previousEmail = $user->email;

        $nameChanged = $newName !== $previousName;
        $emailChanged = $newEmail !== $previousEmail;
        $passwordChanged = is_string($newPassword) && $newPassword !== '';

        $changedFields = [];
        $metadata = [];

        if ($nameChanged) {
            $changedFields[] = 'name';
            $metadata['previous_name'] = $previousName;
            $metadata['new_name'] = $newName;
        }

        if ($emailChanged) {
            $changedFields[] = 'email';
            $metadata['previous_email'] = $previousEmail;
            $metadata['new_email'] = $newEmail;
        }

        if ($passwordChanged) {
            $changedFields[] = 'password';
            $metadata['password_updated'] = true;
        }

        if ($changedFields === []) {
            return redirect()
                ->route('admin.users.index')
                ->with('status', "No se realizaron cambios en {$user->name}.");
        }

        $metadata['changed_fields'] = $changedFields;

        $user->forceFill([
            'name' => $newName,
            'email' => $newEmail,
        ]);

        if ($passwordChanged) {
            $user->password = $newPassword;
        }

        if ($emailChanged || $passwordChanged) {
            $user->setRememberToken(Str::random(60));
        }

        $user->save();

        $this->audit->log('user.updated', $user, $metadata, $request->user());

        return redirect()
            ->route('admin.users.index')
            ->with('status', "Datos de {$user->name} actualizados correctamente.");
    }

    public function updateRole(Request $request, User $user): RedirectResponse
    {
        $this->protectMasterAdmin($request, $user);

        $validated = $request->validate([
            'role' => ['required', 'string', Rule::in(self::AVAILABLE_ROLES)],
        ]);

        if ($user->is($request->user()) && $validated['role'] !== 'Administrador') {
            return back()->with('error', 'No puedes quitarte tu propio rol de Administrador.');
        }

        $previousRole = $user->getRoleNames()->first();
        $user->syncRoles([$validated['role']]);

        $this->audit->log('user.role_updated', $user, [
            'previous_role' => $previousRole,
            'new_role' => $validated['role'],
        ], $request->user());

        return back()->with('status', "Rol de {$user->name} actualizado a {$validated['role']}.");
    }

    public function toggleStatus(Request $request, User $user): RedirectResponse
    {
        $this->protectMasterAdmin($request, $user);

        if ($user->is($request->user())) {
            return back()->with('error', 'No puedes desactivar tu propia cuenta.');
        }

        $user->forceFill([
            'is_active' => ! $user->is_active,
        ])->save();

        if (! $user->is_active && config('session.driver') === 'database') {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        $this->audit->log('user.status_toggled', $user, [
            'is_active' => $user->is_active,
        ], $request->user());

        $stateLabel = $user->is_active ? 'activada' : 'desactivada';

        return back()->with('status', "La cuenta de {$user->name} fue {$stateLabel}.");
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        $actor = $request->user();

        if ($user->isMasterAdmin()) {
            abort(403, 'La cuenta maestra de administrador no puede eliminarse.');
        }

        if ($actor && $user->is($actor)) {
            abort(403, 'No puedes eliminar tu propia cuenta mientras tienes sesión activa.');
        }

        if ($user->hasRole('Administrador') && $user->is_active) {
            $hasAnotherActiveAdmin = User::query()
                ->active()
                ->role('Administrador')
                ->whereKeyNot($user->id)
                ->exists();

            if (! $hasAnotherActiveAdmin) {
                abort(403, 'Debe existir al menos un Administrador activo en el sistema.');
            }
        }

        $originalName = $user->name;
        $originalEmail = Str::lower((string) $user->email);
        $previousRole = $user->getRoleNames()->first();

        DB::transaction(function () use ($user, $actor, $originalName, $originalEmail, $previousRole): void {
            // Registrar evento en audit_logs antes de mutar datos del usuario.
            $this->audit->log('user.deleted', $user, [
                'actor_name' => $actor?->name,
                'actor_email' => $actor?->email,
                'deleted_user_name' => $originalName,
                'deleted_user_email' => $originalEmail,
                'role' => $previousRole,
            ], $actor);

            FolderPermission::query()->forUser($user->id)->delete();
            Notification::query()->where('user_id', $user->id)->delete();
            DB::table('password_reset_tokens')->where('email', $originalEmail)->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();

            // Liberar el correo único antes de aplicar SoftDelete, conservando carpetas/documentos/comentarios.
            $releasedEmail = mb_substr('deleted_'.now()->timestamp.'_'.$user->id.'_'.$originalEmail, 0, 255);

            $user->forceFill([
                'email' => $releasedEmail,
                'is_active' => false,
                'remember_token' => Str::random(60),
            ])->save();

            $user->delete();
        });

        return redirect()
            ->route('admin.users.index')
            ->with('status', "Usuario {$originalName} eliminado correctamente. Sus registros históricos permanecen intactos.");
    }

    private function protectMasterAdmin(Request $request, User $user): void
    {
        $actor = $request->user();

        if ($user->isMasterAdmin() && (! $actor || ! $user->is($actor))) {
            abort(403, 'La cuenta maestra de administrador no puede ser modificada por otro usuario.');
        }
    }
}
