<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_login_screen_can_be_rendered(): void
    {
        $this->get('/login')
            ->assertStatus(200)
            ->assertSee('Iniciar sesión')
            ->assertSee('Ingresar al sistema')
            ->assertSee('Ocultar contraseña')
            ->assertSee('Mostrar contraseña')
            ->assertSee(route('password.request'), false);
    }

    public function test_active_user_can_authenticate_and_logout(): void
    {
        $user = User::factory()->create([
            'email' => 'usuario@sdr.local',
            'password' => Hash::make('Sdr2026!'),
        ]);

        $response = $this->post('/login', [
            'email' => 'usuario@sdr.local',
            'password' => 'Sdr2026!',
        ]);

        $this->assertAuthenticatedAs($user);
        $response->assertRedirect('/');

        $this->get('/')
            ->assertOk()
            ->assertSee('action="'.route('logout').'"', false);

        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_inactive_user_cannot_authenticate(): void
    {
        User::factory()->create([
            'email' => 'inactivo@sdr.local',
            'password' => Hash::make('Sdr2026!'),
            'is_active' => false,
        ]);

        $response = $this->from('/login')->post('/login', [
            'email' => 'inactivo@sdr.local',
            'password' => 'Sdr2026!',
        ]);

        $this->assertGuest();
        $response->assertRedirect('/login')
            ->assertSessionHasErrors('email');

        $this->assertStringContainsString(
            'desactivada',
            session('errors')->first('email')
        );
    }

    public function test_registration_is_disabled(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register', [
            'name' => 'Nuevo Usuario',
            'email' => 'nuevo@sdr.local',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])->assertNotFound();
    }

    public function test_password_reset_screens_are_enabled_and_two_factor_is_disabled(): void
    {
        $this->get('/forgot-password')
            ->assertStatus(200)
            ->assertSee('Recuperar contraseña');

        $this->get('/reset-password/sample-token?email=usuario@sdr.local')
            ->assertStatus(200)
            ->assertSee('Restablecer contraseña');

        $this->get('/two-factor-challenge')->assertNotFound();
    }

    public function test_auth_validation_and_pagination_messages_are_localized_in_spanish(): void
    {
        $this->assertSame('es', config('app.locale'));
        $this->assertSame('es', config('app.fallback_locale'));
        $this->assertSame('&laquo; Anterior', __('pagination.previous'));
        $this->assertSame('Siguiente &raquo;', __('pagination.next'));

        $this->from('/login')
            ->post('/login', [])
            ->assertRedirect('/login')
            ->assertSessionHasErrors(['email', 'password']);

        $this->assertSame('El campo correo electrónico es obligatorio.', session('errors')->first('email'));
        $this->assertSame('El campo contraseña es obligatorio.', session('errors')->first('password'));

        $this->from('/login')
            ->post('/login', [
                'email' => 'noexiste@sdr.local',
                'password' => 'ClaveErronea2026!',
            ])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');

        $this->assertSame('Estas credenciales no coinciden con nuestros registros.', session('errors')->first('email'));

        $this->from('/forgot-password')
            ->post('/forgot-password', [
                'email' => 'desconocido@sdr.local',
            ])
            ->assertRedirect('/forgot-password')
            ->assertSessionHasErrors('email');

        $this->assertSame(
            'No podemos encontrar un usuario con esa dirección de correo electrónico.',
            session('errors')->first('email')
        );
    }

    public function test_login_regenerates_session_id_and_logout_invalidates_session_and_csrf_token(): void
    {
        $user = User::factory()->create([
            'email' => 'sesion@sdr.local',
            'password' => Hash::make('Sdr2026!'),
            'is_active' => true,
        ]);

        $this->get('/login')->assertOk();
        $preLoginSessionId = session()->getId();

        $this->post('/login', [
            'email' => 'SESION@SDR.LOCAL',
            'password' => 'Sdr2026!',
        ])->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $authSessionId = session()->getId();
        $authCsrfToken = csrf_token();

        $this->assertNotSame($preLoginSessionId, $authSessionId);
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'login',
            'actor_id' => $user->id,
        ]);

        $this->post('/logout')->assertRedirect('/');

        $this->assertGuest();
        $this->assertNotSame($authSessionId, session()->getId());
        $this->assertNotSame($authCsrfToken, csrf_token());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'logout',
            'actor_id' => $user->id,
        ]);
    }

    public function test_login_rate_limiting_blocks_after_five_attempts_and_logs_audit_for_dashboard(): void
    {
        $admin = User::factory()->create([
            'email' => 'admin-rate@sdr.local',
            'password' => Hash::make('Sdr2026!'),
            'is_active' => true,
        ]);
        $admin->syncRoles(['Administrador']);

        $target = User::factory()->create([
            'email' => 'objetivo-fuerza@sdr.local',
            'password' => Hash::make('ClaveSegura2026!'),
            'is_active' => true,
        ]);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->from('/login')
                ->post('/login', [
                    'email' => $target->email,
                    'password' => 'Incorrecta'.$attempt,
                ])
                ->assertRedirect('/login')
                ->assertSessionHasErrors('email');
        }

        $this->assertSame(5, AuditLog::where('action', 'login_failed')->count());

        // 6° intento dentro del minuto queda bloqueado y se registra como login_locked.
        $lockedResponse = $this->from('/login')
            ->post('/login', [
                'email' => $target->email,
                'password' => 'ClaveSegura2026!',
            ]);

        $this->assertGuest();
        $lockedResponse->assertRedirect('/login')
            ->assertSessionHasErrors('email');
        $this->assertStringContainsString(
            'Demasiados intentos de acceso.',
            session('errors')->first('email')
        );

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'login_locked',
            'actor_id' => $target->id,
        ]);

        $lockLog = AuditLog::where('action', 'login_locked')->firstOrFail();
        $this->assertSame('Acceso bloqueado por intentos fallidos', $lockLog->actionLabel());

        // Métrica "Seguridad (24h)" del Dashboard contabiliza intentos fallidos y bloqueos.
        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Seguridad (24h)')
            ->assertSee('6 fallidos');

        // Peticiones JSON bloqueadas reciben HTTP 429 explícito.
        $this->postJson('/login', [
            'email' => $target->email,
            'password' => 'ClaveSegura2026!',
        ])->assertStatus(429);
    }

    public function test_inactive_account_protects_details_and_mid_session_deactivation_forces_logout(): void
    {
        $admin = User::factory()->create([
            'email' => 'admin-sec@sdr.local',
            'password' => Hash::make('Sdr2026!'),
            'is_active' => true,
        ]);
        $admin->syncRoles(['Administrador']);

        $inactive = User::factory()->create([
            'email' => 'bloqueado@sdr.local',
            'password' => Hash::make('ClaveValida2026!'),
            'is_active' => false,
        ]);

        // Contraseña incorrecta en cuenta inactiva NO revela estado de la cuenta.
        $this->from('/login')
            ->post('/login', [
                'email' => $inactive->email,
                'password' => 'OtraClave!',
            ])
            ->assertRedirect('/login')
            ->assertSessionHasErrors([
                'email' => 'Estas credenciales no coinciden con nuestros registros.',
            ]);

        // Contraseña correcta en cuenta inactiva muestra mensaje claro y registra auditoría.
        $this->from('/login')
            ->post('/login', [
                'email' => $inactive->email,
                'password' => 'ClaveValida2026!',
            ])
            ->assertRedirect('/login')
            ->assertSessionHasErrors([
                'email' => 'Tu cuenta está desactivada. Contacta al administrador del sistema.',
            ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'login_failed',
            'actor_id' => $inactive->id,
        ]);

        // Usuario activo con sesión iniciada es expulsado en su siguiente petición si es desactivado.
        $activeUser = User::factory()->create([
            'email' => 'activo-sesion@sdr.local',
            'password' => Hash::make('Sdr2026!'),
            'is_active' => true,
        ]);
        $activeUser->syncRoles(['Colaborador']);

        $this->post('/login', [
            'email' => $activeUser->email,
            'password' => 'Sdr2026!',
        ])->assertRedirect('/');
        $this->assertAuthenticatedAs($activeUser);

        $activeUser->forceFill(['is_active' => false])->save();

        // Petición web redirige al login, cierra sesión e invalida token.
        $sessionIdBeforeRevoke = session()->getId();
        $this->actingAs($activeUser)
            ->get('/')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertNotSame($sessionIdBeforeRevoke, session()->getId());

        // Petición JSON también cierra sesión y devuelve 403.
        $this->actingAs($activeUser)
            ->getJson(route('notifications.unread-count'))
            ->assertForbidden()
            ->assertJsonPath('message', 'Tu cuenta está desactivada. Contacta al administrador del sistema.');
        $this->assertGuest();

        // Administrador puede reactivar vía toggleStatus.
        $this->actingAs($admin)
            ->patch(route('admin.users.toggle-status', $activeUser))
            ->assertRedirect();
        $this->assertTrue($activeUser->fresh()->is_active);
    }
}
