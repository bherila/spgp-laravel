<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use BWH\AuthManager\Embedded\EmbeddedContext;
use BWH\AuthManager\Models\User as ProviderUser;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\EmbeddedAuthTestCase;

/**
 * The provider mounted at /auth: sign-in goes through it, the
 * local credential pages are gone, and the one-time import moves this application's
 * accounts and passkeys into it with the host configuration in config/auth-manager-embedded.php.
 */
class EmbeddedSignInTest extends EmbeddedAuthTestCase
{
    public function test_the_provider_is_mounted_and_login_goes_through_it(): void
    {
        $this->registerClient();

        $this->get('/auth/login')->assertOk();
        $this->get('/login')->assertRedirectContains(self::ORIGIN.'/auth/oauth/authorize');
        // Served, and refusing a response for a flow this session never started.
        $this->get('/oauth/callback')->assertForbidden();
    }

    public function test_a_denied_application_returns_to_the_real_embedded_launcher_without_ending_its_provider_session(): void
    {
        config(['auth-manager.sign_in.code_after_password' => false, 'application-registry.default_application' => 'spgp']);
        [$provider, $client, $secret] = $this->grantedClient('synthetic-launch@example.test');
        config([
            'bherila-auth.oauth_client.client_id' => (string) $client->getKey(),
            'bherila-auth.oauth_client.client_secret' => $secret,
        ]);
        $this->get('/auth/login')->assertOk();
        $signedIn = $this->post('/auth/login', ['email' => $provider->email, 'password' => self::PASSWORD])->assertRedirect();
        $providerCookie = $signedIn->getCookie('auth_manager_session');
        $this->assertNotNull($providerCookie);
        $this->assertAuthenticatedAs($provider, 'auth-manager');
        $this->assertGuest('web');
        Http::preventStrayRequests();
        Http::fake([
            self::ORIGIN.'/auth/oauth/token' => Http::response(['token_type' => 'Bearer', 'access_token' => 'synthetic-access-token', 'expires_in' => 3600]),
            self::ORIGIN.'/auth/api/oauth/user' => Http::response([
                'sub' => (string) $provider->getKey(), 'name' => 'Synthetic Person',
                'email' => $provider->email, 'email_verified' => false,
            ]),
        ]);

        $this->freshRequest()->withSession(['oauth.login.state' => 'expected-state', 'oauth.login.code_verifier' => str_repeat('v', 64)])
            ->get('/oauth/callback?state=expected-state&code=synthetic-code')
            ->assertRedirect(self::ORIGIN.'/auth/applications?access_denied=1');
        $this->assertGuest('web');
        $this->assertSame(0, User::count());

        $this->freshRequest()->withCookie('auth_manager_session', (string) $providerCookie->getValue())
            ->get('/auth/applications?access_denied=1')->assertOk()
            ->assertSee('That application is not available to this account.');
        $this->assertAuthenticatedAs($provider, 'auth-manager');
        $this->assertGuest('web');
        Http::assertSentCount(2);
    }

    public function test_local_credential_pages_are_not_served(): void
    {
        $this->get('/forgot-password')->assertNotFound();
        $this->get('/reset-password/a-token')->assertNotFound();
        $this->post('/login', ['email' => 'a@example.test', 'password' => 'x'])->assertStatus(405);
        $this->postJson('/api/passkeys/auth/options')->assertNotFound();
        $this->postJson('/api/auth/forgot-password', ['email' => 'a@example.test'])->assertNotFound();
        // Registration is a season invite code redeemed at the provider (docs/season-codes.md).
        $this->get('/register')->assertRedirectContains('/auth/codes');
        $this->post('/register', ['email' => 'a@example.test', 'password' => 'x'])->assertStatus(405);
    }

    public function test_the_import_moves_accounts_with_their_passkeys_and_binds_them(): void
    {
        [$client] = $this->registerClient();
        $owner = User::factory()->create(['first_name' => 'Pat', 'last_name' => 'Owner', 'email' => 'owner@example.test', 'is_admin' => true]);
        $member = User::factory()->create(['first_name' => 'Sam', 'last_name' => 'Member', 'email' => 'member@example.test']);
        $credentialId = base64_encode(random_bytes(32));
        DB::table('auth_passkeys')->insert([
            'user_id' => $owner->getKey(),
            'credential_id' => $credentialId,
            'credential_id_hash' => hash('sha256', $credentialId),
            'public_key' => base64_encode(random_bytes(64)),
            'counter' => 7,
            'aaguid' => '00000000-0000-0000-0000-000000000000',
            'rp_id' => '127.0.0.1',
            'name' => 'Laptop',
            'transports' => json_encode(['internal']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $passkeyOptions = ['--copy-passkeys' => true, '--rp-id' => '127.0.0.1', '--origin' => self::ORIGIN];

        // The dry run changes nothing.
        $this->assertImport($passkeyOptions);
        $this->assertNull($owner->fresh()->oauth_subject);

        $this->assertImport([...$passkeyOptions, '--apply' => true]);

        foreach ([$owner, $member] as $account) {
            $account->refresh();
            $this->assertSame('spgp', $account->oauth_provider);
            $this->assertSame((string) $account->getKey(), $account->oauth_subject);
        }
        $this->assertSame(1, (int) DB::table('local_identity_migrations')->where('user_id', $owner->getKey())->value('passkeys_copied'));
        $this->assertSame((string) $client->getKey(), DB::table('local_identity_migrations')->where('user_id', $member->getKey())->value('client_id'));

        app(EmbeddedContext::class)->run(function () use ($owner, $member): void {
            $provider = ProviderUser::query()->findOrFail($owner->getKey());
            $this->assertSame('Pat Owner', $provider->name);
            $this->assertSame('owner@example.test', $provider->email);
            $this->assertSame($owner->getAuthPassword(), $provider->getAuthPassword());
            $this->assertSame('Sam Member', ProviderUser::query()->findOrFail($member->getKey())->name);
            $this->assertSame(1, DB::table('webauthn_credentials')->where('user_id', $owner->getKey())->count());
        });

        // Rerunning is a verified no-op.
        $this->assertImport([...$passkeyOptions, '--apply' => true]);
    }

    /** @param  array<string, mixed>  $options */
    private function assertImport(array $options): void
    {
        $exit = Artisan::call('auth-manager:import-host-identities', [...$options, '--json' => true]);
        $this->assertSame(0, $exit, Artisan::output());
    }

    public function test_the_deploy_check_refuses_signing_keys_that_a_deploy_would_wipe(): void
    {
        $this->artisan('spgp:check-auth-deployable')->assertSuccessful();

        config(['auth-manager-embedded.keys_path' => storage_path('app/private/auth-manager/oauth')]);
        $this->artisan('spgp:check-auth-deployable')->assertFailed();

        config(['auth-manager-embedded.keys_path' => base_path('keys')]);
        $this->artisan('spgp:check-auth-deployable')->assertFailed();

        config(['auth-manager-embedded.keys_path' => null]);
        $this->artisan('spgp:check-auth-deployable')->assertFailed();

        config(['auth-manager-embedded.keys_path' => $this->keysDirectory.'/missing']);
        $this->artisan('spgp:check-auth-deployable')->assertFailed();
    }
}
