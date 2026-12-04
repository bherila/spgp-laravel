<?php

namespace Tests\Feature;

use App\Models\User;
use BWH\Auth\Models\AuthAuditLog;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
    }

    /**
     * Test that the login page is accessible.
     */
    public function test_login_goes_to_the_identity_provider(): void
    {
        config([
            'bherila-auth.oauth_client.base_url' => 'https://app.example.test/auth',
            'bherila-auth.oauth_client.client_id' => 'spgp-client',
            'bherila-auth.oauth_client.client_secret' => 'spgp-secret',
        ]);

        $this->get('/login')->assertRedirectContains('https://app.example.test/auth/oauth/authorize');
    }

    /**
     * Registration is a season invite code redeemed at the identity provider (docs/season-codes.md).
     */
    public function test_register_goes_to_the_identity_providers_code_page(): void
    {
        config(['bherila-auth.oauth_client.base_url' => 'https://app.example.test/auth']);

        $this->get('/register')->assertRedirect('https://app.example.test/auth/codes');
        $this->get('/register?code=SPRING2027')->assertRedirect('https://app.example.test/auth/codes?code=SPRING2027');
    }

    /**
     * This application collects no passwords: there is nothing to post a registration to.
     */
    public function test_there_is_no_local_registration_form_to_post(): void
    {
        $this->post('/register', [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'test@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'invite_code' => 'SPRING2027',
            'agreement' => 'on',
        ])->assertStatus(405);

        $this->assertDatabaseMissing('users', ['email' => 'test@example.test']);
    }

    /**
     * Test that unauthenticated users are redirected from dashboard.
     */
    public function test_unauthenticated_users_cannot_access_dashboard(): void
    {
        $response = $this->get('/dashboard');
        $response->assertRedirect('/login');
    }

    /**
     * Test that authenticated users can access dashboard.
     */
    public function test_authenticated_users_can_access_dashboard(): void
    {
        $user = User::create([
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'test@example.com',
            'password' => bcrypt('password'),
            'agreement_accepted_at' => now(),
        ]);

        $response = $this->actingAs($user)->get('/dashboard');
        $response->assertStatus(200);
    }

    /**
     * Test that authenticated users can logout.
     */
    public function test_users_can_logout(): void
    {
        $user = User::create([
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'test@example.com',
            'password' => bcrypt('password'),
        ]);

        $response = $this->actingAs($user)->post('/logout');
        $response->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_logout_writes_package_audit_log(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->post('/logout');

        $response->assertRedirect('/');

        $log = AuthAuditLog::query()->firstOrFail();
        $this->assertSame(AuthAuditLog::EVENT_LOGGED_OUT, $log->event);
        $this->assertTrue($log->succeeded);
        $this->assertSame($user->id, $log->user_id);
    }
}
