<?php

namespace Tests\Feature;

use App\Models\InviteCode;
use App\Models\User;
use BWH\Auth\Models\AuthAuditLog;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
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
     * Test that the register page is accessible.
     */
    public function test_register_page_is_accessible(): void
    {
        $response = $this->get('/register');
        $response->assertStatus(200);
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
     * Test that registration requires a valid invite code.
     */
    public function test_registration_requires_valid_invite_code(): void
    {
        $response = $this->post('/register', [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'test@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'invite_code' => 'INVALID_CODE',
            'agreement' => 'on',
        ]);

        $response->assertSessionHasErrors('invite_code');
        $this->assertDatabaseMissing('users', ['email' => 'test@example.com']);
    }

    /**
     * Test that registration works with a valid invite code.
     */
    public function test_registration_works_with_valid_invite_code(): void
    {
        config(['bherila-auth.oauth_client.base_url' => 'https://app.example.test/auth']);
        Http::fake(['https://app.example.test/auth/api/application-identities' => Http::response(['contract_version' => 1, 'subject' => '400', 'initial_credential_version' => 0], 201)]);
        $inviteCode = InviteCode::create([
            'invite_code' => 'VALID_CODE',
            'max_number_of_uses' => 10,
        ]);

        $response = $this->post('/register', [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'test@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'invite_code' => 'VALID_CODE',
            'agreement' => 'on',
        ]);

        // The person signs in at the provider next.
        $response->assertOk()->assertSee('Continue to sign in');
        $this->assertGuest();
        $user = User::where('email', 'test@example.com')->first();
        $this->assertNotNull($user);
        $this->assertEquals('Test', $user->first_name);
        $this->assertEquals('User', $user->last_name);
        $this->assertNotNull($user->agreement_accepted_at, 'Registering accepts the agreement');
        $this->assertTrue(
            $user->inviteCodes()->where('invite_codes.id', $inviteCode->id)->exists(),
            'User should be linked to the invite code via pivot table'
        );
    }

    /**
     * Test that exhausted invite codes cannot be used.
     */
    public function test_exhausted_invite_code_cannot_be_used(): void
    {
        $inviteCode = InviteCode::create([
            'invite_code' => 'LIMITED_CODE',
            'max_number_of_uses' => 1,
        ]);

        // First user uses the code (via the pivot table)
        $firstUser = User::create([
            'first_name' => 'First',
            'last_name' => 'User',
            'email' => 'first@example.com',
            'password' => bcrypt('password'),
        ]);
        $firstUser->inviteCodes()->attach($inviteCode->id);

        // Second user tries to use same code
        $response = $this->post('/register', [
            'first_name' => 'Second',
            'last_name' => 'User',
            'email' => 'second@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'invite_code' => 'LIMITED_CODE',
            'agreement' => 'on',
        ]);

        $response->assertSessionHasErrors('invite_code');
        $this->assertDatabaseMissing('users', ['email' => 'second@example.com']);
    }

    /**
     * Test that registration requires agreement checkbox to be checked.
     */
    public function test_registration_requires_agreement(): void
    {
        InviteCode::create([
            'invite_code' => 'AGREE_CODE',
            'max_number_of_uses' => 5,
        ]);

        $response = $this->post('/register', [
            'first_name' => 'Agree',
            'last_name' => 'User',
            'email' => 'agree@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'invite_code' => 'AGREE_CODE',
            // agreement omitted on purpose
        ]);

        $response->assertSessionHasErrors('agreement');
        $this->assertDatabaseMissing('users', ['email' => 'agree@example.com']);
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

    /**
     * Test that registration requires first_name.
     */
    public function test_registration_requires_first_name(): void
    {
        InviteCode::create([
            'invite_code' => 'NAME_CODE',
            'max_number_of_uses' => 5,
        ]);

        $response = $this->post('/register', [
            'last_name' => 'User',
            'email' => 'test@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'invite_code' => 'NAME_CODE',
            'agreement' => 'on',
        ]);

        $response->assertSessionHasErrors('first_name');
        $this->assertDatabaseMissing('users', ['email' => 'test@example.com']);
    }

    /**
     * Test that registration requires last_name.
     */
    public function test_registration_requires_last_name(): void
    {
        InviteCode::create([
            'invite_code' => 'NAME_CODE2',
            'max_number_of_uses' => 5,
        ]);

        $response = $this->post('/register', [
            'first_name' => 'Test',
            'email' => 'test@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'invite_code' => 'NAME_CODE2',
            'agreement' => 'on',
        ]);

        $response->assertSessionHasErrors('last_name');
        $this->assertDatabaseMissing('users', ['email' => 'test@example.com']);
    }
}
