<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class SsoTest extends TestCase
{
    private const PORTAL_LOGIN = 'https://sso.test/login?app=sipas';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        // Selalu SQLite in-memory, supaya test tidak pernah menyentuh database MySQL asli.
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.sso' => [
                'portal_url' => 'https://sso.test/',
                'app_code' => 'sipas',
                'secret' => 'test-secret',
            ],
        ]);
        $this->assertSame('sqlite', Schema::getConnection()->getDriverName());
        (require database_path('migrations/2014_10_11_000001_create_perusahaan_table.php'))->up();
        (require database_path('migrations/2014_10_11_000002_create_departemen_table.php'))->up();
        (require database_path('migrations/2014_10_12_000000_create_users_table.php'))->up();
        (require database_path('migrations/2026_08_12_074621_add_nama_karyawan_to_users_table.php'))->up();
        (require database_path('migrations/2026_08_18_105258_add_email_users_table.php'))->up();
        (require database_path('migrations/2026_08_26_093851_create_activity_logs_table.php'))->up();

        // Baris perusahaan & departemen tidak relevan untuk test ini
        Schema::disableForeignKeyConstraints();

        $this->user = User::create([
            'nrk' => '00123', 'nama_karyawan' => 'Budi', 'password' => 'x',
            'id_perusahaan' => 1, 'id_departemen' => 1, 'is_admin' => 1,
        ]);
    }

    /** Membuat URL dengan cara yang sama seperti AppLaunchController di Portal. */
    private function callbackUrl(array $overrides = [], string $secret = 'test-secret'): string
    {
        $data = base64_encode(json_encode(array_merge([
            'nrk' => '00123',
            'name' => 'Budi',
            'email' => null,
            'jabatan' => null,
            'iat' => now()->timestamp,
            'exp' => now()->addMinutes(2)->timestamp,
            'jti' => (string) Str::uuid(),
        ], $overrides)));

        return '/sso/callback?data=' . urlencode($data) . '&sig=' . hash_hmac('sha256', $data, $secret);
    }

    public function test_guests_are_sent_to_portal(): void
    {
        $this->get('/home')->assertRedirect(self::PORTAL_LOGIN);
        $this->get('/login')->assertRedirect(self::PORTAL_LOGIN);
        $this->post('/login', ['nrk' => '00123', 'password' => 'x'])->assertRedirect(self::PORTAL_LOGIN);
        $this->getJson('/home')->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_environment_and_return_url_are_sent_when_configured(): void
    {
        config(['services.sso.env' => 'development', 'services.sso.return_url' => 'http://127.0.0.1:8000']);
        $expected = self::PORTAL_LOGIN . '&env=development&url=http%3A%2F%2F127.0.0.1%3A8000';

        $this->get('/home')->assertRedirect($expected);
        $this->get('/login')->assertRedirect($expected);

        config(['services.sso.env' => '', 'services.sso.return_url' => '']);
        $this->get('/login')->assertRedirect(self::PORTAL_LOGIN);
    }

    public function test_local_registration_and_password_reset_are_closed(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register')->assertNotFound();
        $this->get('/password/reset')->assertNotFound();
    }

    public function test_incomplete_config_shows_error_instead_of_redirect_loop(): void
    {
        config(['services.sso.portal_url' => null]);

        $this->get('/login')->assertStatus(500)->assertSee('Konfigurasi SSO');
    }

    public function test_valid_payload_logs_in_and_records_activity(): void
    {
        $this->get($this->callbackUrl())->assertRedirect('/home');

        $this->assertAuthenticatedAs($this->user);
        // Tepat satu log: dicatat oleh listener, bukan oleh controller
        $this->assertDatabaseCount('activity_logs', 1);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'login', 'user_id' => $this->user->id, 'notes' => 'Login via SSO.',
        ]);
    }

    public function test_user_returns_to_originally_requested_page(): void
    {
        $this->get('/users');
        $this->get($this->callbackUrl())->assertRedirect('/users');
    }

    public function test_bad_requests_are_rejected(): void
    {
        $this->get('/sso/callback')->assertStatus(400);
        $this->get('/sso/callback?data[]=a&sig[]=b')->assertStatus(400);
        $this->get($this->callbackUrl(['jti' => null]))->assertStatus(400);
        $this->get($this->callbackUrl([], 'wrong'))->assertStatus(403);
        $this->get($this->callbackUrl(['nrk' => 'XXX']))->assertStatus(403)->assertSee('belum terdaftar');
        $this->get($this->callbackUrl(['exp' => now()->subSecond()->timestamp]))->assertStatus(419);
        config(['services.sso.secret' => null]);
        $this->get($this->callbackUrl([], ''))->assertStatus(500);
        $this->assertGuest();
    }

    public function test_link_can_only_be_used_once(): void
    {
        $url = $this->callbackUrl();
        $this->get($url)->assertRedirect('/home');
        auth()->logout();

        $this->get($url)->assertStatus(409);
        $this->assertGuest();
    }

    public function test_logout_goes_to_portal_and_records_activity(): void
    {
        $this->actingAs($this->user)->post('/logout')->assertRedirect(self::PORTAL_LOGIN);
        $this->assertGuest();
        $this->assertDatabaseHas('activity_logs', ['action' => 'logout', 'user_id' => $this->user->id]);
    }
}
