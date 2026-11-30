<?php

namespace Tests\Feature\Auth;

use App\Models\InviteCode;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Under embedded sign-in, registration stays here (invite code and agreement), and creates
 * the person's identity at the provider through its application-owned registration
 * endpoint. The account is bound to the returned subject; nobody is signed in locally.
 */
class EmbeddedRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'https://app.example.test/auth/api/application-identities';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        config([
            'auth.sign_in' => 'embedded',
            'bherila-auth.oauth_client.provider' => 'spgp',
            'bherila-auth.oauth_client.base_url' => 'https://app.example.test/auth',
            'bherila-auth.oauth_client.client_id' => 'spgp-client',
            'bherila-auth.oauth_client.client_secret' => 'spgp-secret',
        ]);
        InviteCode::create(['invite_code' => 'VALID_CODE', 'max_number_of_uses' => 10]);
        Http::preventStrayRequests();
    }

    public function test_registration_creates_the_provider_identity_and_binds_the_account(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['contract_version' => 1, 'subject' => '324', 'initial_credential_version' => 0], 201)]);

        $this->post('/register', $this->form())->assertOk()->assertSee('Continue to sign in');

        $user = User::where('email', 'new@example.test')->sole();
        $this->assertSame('spgp', $user->oauth_provider);
        $this->assertSame('324', $user->oauth_subject);
        $this->assertNotNull($user->registration_id);
        $this->assertGuest();
        $this->assertTrue($user->inviteCodes()->exists());

        Http::assertSent(fn (Request $request): bool => $request->url() === self::ENDPOINT
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('spgp-client:spgp-secret'))
            && $request->data() === [
                'external_id' => $user->registration_id,
                'name' => 'New Person',
                'email' => 'new@example.test',
                'password_hash' => $user->getAuthPassword(),
            ]);
    }

    public function test_an_unreachable_provider_leaves_the_account_registered_and_the_retry_binds_it(): void
    {
        $answers = [Http::response(['message' => 'unavailable'], 503), Http::response(['contract_version' => 1, 'subject' => '324', 'initial_credential_version' => 0], 200)];
        $sent = [];
        Http::fake([self::ENDPOINT => function (Request $request) use (&$answers, &$sent) {
            $sent[] = $request->data();

            return array_shift($answers);
        }]);

        $this->post('/register', $this->form())->assertOk()->assertSee('still finishing');

        $user = User::where('email', 'new@example.test')->sole();
        $this->assertNull($user->oauth_subject);
        $this->assertNotNull($user->registration_id);

        $this->artisan('spgp:register-pending-identities')->assertSuccessful();

        $this->assertSame('324', $user->fresh()->oauth_subject);
        // The retry repeats the identical request, which the provider answers with the same subject.
        $this->assertCount(2, $sent);
        $this->assertSame($sent[0], $sent[1]);
    }

    public function test_the_retry_reports_accounts_still_waiting(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['message' => 'unavailable'], 503)]);
        $this->post('/register', $this->form())->assertOk();

        $this->artisan('spgp:register-pending-identities')->assertFailed();
    }

    public function test_an_administrator_created_account_gets_its_provider_identity(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['contract_version' => 1, 'subject' => '330', 'initial_credential_version' => 0], 201)]);
        $admin = User::factory()->create(['is_admin' => true, 'oauth_provider' => 'spgp', 'oauth_subject' => '1']);

        $this->actingAs($admin)->postJson('/api/admin/users', [
            'first_name' => 'Made', 'last_name' => 'ByAdmin', 'email' => 'made@example.test', 'password' => 'a-long-enough-password-1',
        ])->assertCreated()->assertJsonPath('oauth_subject', null);

        $user = User::where('email', 'made@example.test')->sole();
        $this->assertSame('330', $user->oauth_subject);
        $this->assertNotNull($user->registration_id);
        Http::assertSent(fn (Request $request): bool => $request['email'] === 'made@example.test' && $request['name'] === 'Made ByAdmin');
    }

    public function test_the_create_user_command_gives_the_account_its_provider_identity(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['contract_version' => 1, 'subject' => '331', 'initial_credential_version' => 0], 201)]);

        $this->artisan('user:create', ['email' => 'cli@example.test', '--first-name' => 'Cli', '--last-name' => 'Made', '--password' => 'a-long-enough-password-1'])
            ->assertSuccessful();

        $this->assertSame('331', User::where('email', 'cli@example.test')->sole()->oauth_subject);
    }

    public function test_the_admin_editor_refuses_sign_in_credential_changes_but_keeps_other_edits(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create(['email' => 'member@example.test', 'first_name' => 'Old']);
        $hash = $member->getAuthPassword();

        $this->actingAs($admin)->putJson("/api/admin/users/{$member->id}", ['email' => 'other@example.test'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->actingAs($admin)->putJson("/api/admin/users/{$member->id}", ['email' => 'member@example.test', 'password' => 'a-new-password-123'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertSame('member@example.test', $member->fresh()->email);
        $this->assertSame($hash, $member->fresh()->getAuthPassword());

        // The editor always sends the unchanged address with a name edit.
        $this->actingAs($admin)->putJson("/api/admin/users/{$member->id}", ['email' => 'Member@Example.test', 'first_name' => 'New'])->assertOk();
        $this->assertSame('New', $member->fresh()->first_name);
        $this->assertSame('member@example.test', $member->fresh()->email);
    }

    public function test_local_sign_in_registers_and_signs_in_without_the_provider(): void
    {
        config(['auth.sign_in' => 'local']);

        $this->post('/register', $this->form())->assertRedirect('/dashboard');

        $user = User::where('email', 'new@example.test')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->oauth_subject);
        $this->assertNull($user->registration_id);
        Http::assertNothingSent();
    }

    /** @return array<string, string> */
    private function form(): array
    {
        return [
            'first_name' => 'New',
            'last_name' => 'Person',
            'email' => 'new@example.test',
            'password' => 'a-long-enough-password-1',
            'password_confirmation' => 'a-long-enough-password-1',
            'invite_code' => 'VALID_CODE',
            'agreement' => 'on',
        ];
    }
}
