<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use BWH\Auth\Contracts\AuthUserPolicy;
use BWH\Auth\Http\Middleware\RequireActiveProviderSession;
use BWH\Auth\OAuth\AuthenticationRequirement;
use BWH\Auth\OAuth\ProviderApplications;
use BWH\Auth\OAuth\Session\AuthenticationContext;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The sign-in callback. Admission is the provider's grant of this application (its authorize
 * endpoint refuses anyone else), so a granted identity's first sign-in creates the account;
 * after that, the account is found by provider and subject, never by address.
 */
class ProviderSignInTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'bherila-auth.oauth_client.provider' => 'spgp',
            'bherila-auth.oauth_client.base_url' => 'https://app.example.test/auth',
            'bherila-auth.oauth_client.client_id' => 'spgp-client',
            'bherila-auth.oauth_client.client_secret' => 'spgp-secret',
            'bherila-auth.oauth_client.redirect_uri' => 'http://localhost/oauth/callback',
        ]);
    }

    public function test_a_granted_identitys_first_sign_in_creates_the_account(): void
    {
        $this->fakeProvider('512', '  Jordan   de la Cruz ', 'jordan@example.test');

        $this->returnFromProvider()->assertRedirect('/dashboard');

        $user = User::where('oauth_subject', '512')->sole();
        $this->assertSame('spgp', $user->oauth_provider);
        $this->assertSame('Jordan de la', $user->first_name);
        $this->assertSame('Cruz', $user->last_name);
        $this->assertSame('jordan@example.test', $user->email);
        $this->assertNotNull($user->email_verified_at);
        $this->assertFalse($user->isAdmin());
        $this->assertNull($user->registration_id);
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_single_word_name_becomes_the_first_name(): void
    {
        $this->fakeProvider('513', 'Prince', 'prince@example.test');

        $this->returnFromProvider()->assertRedirect('/dashboard');

        $user = User::where('oauth_subject', '513')->sole();
        $this->assertSame(['Prince', ''], [$user->first_name, $user->last_name]);
    }

    public function test_a_returning_sign_in_finds_the_account_by_subject_and_keeps_its_names(): void
    {
        $user = User::factory()->create(['first_name' => 'Pat', 'last_name' => 'Owner', 'email' => 'old@example.test', 'oauth_provider' => 'spgp', 'oauth_subject' => '7']);
        $this->fakeProvider('7', 'Patricia Owner-Renamed', 'new@example.test');

        $this->returnFromProvider()->assertRedirect('/dashboard');

        $this->assertSame(1, User::count());
        $user->refresh();
        $this->assertSame(['Pat', 'Owner'], [$user->first_name, $user->last_name]);
        $this->assertSame('new@example.test', $user->email);
        $this->assertAuthenticatedAs($user);
    }

    public function test_an_address_held_by_another_account_never_links_to_it(): void
    {
        User::factory()->create(['email' => 'taken@example.test']);
        $this->fakeProvider('514', 'Someone Else', 'taken@example.test');

        $this->returnFromProvider();

        $this->assertNull(User::where('email', 'taken@example.test')->sole()->oauth_subject);
        $this->assertSame(0, User::where('oauth_subject', '514')->count());
        $this->assertGuest();
    }

    public function test_an_unverified_address_is_refused_before_any_account_is_created(): void
    {
        $this->fakeProvider('515', 'Not Verified', 'unverified@example.test', emailVerified: false);

        $this->withSession(['oauth.login.state' => 'expected-state', 'oauth.login.code_verifier' => str_repeat('v', 64)])
            ->getJson('/oauth/callback?state=expected-state&code=authorization-code')->assertForbidden();

        $this->assertSame(0, User::count());
        $this->assertGuest();
    }

    public function test_both_sign_out_routes_end_the_session(): void
    {
        foreach (['/logout', '/api/logout'] as $path) {
            $this->actingAs(User::factory()->create(['oauth_provider' => 'spgp', 'oauth_subject' => (string) random_int(1000, 9999)]));

            $this->assertProviderSignOut($this->post($path));

            $this->assertGuest();
        }
    }

    public function test_every_web_route_ends_sessions_the_provider_has_ended(): void
    {
        $this->assertContains(RequireActiveProviderSession::class, $this->app['router']->getMiddlewareGroups()['web']);
    }

    public function test_the_app_entry_starts_its_own_pkce_flow_and_finishes_on_the_signed_in_home(): void
    {
        $response = $this->get('/login')->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('https://app.example.test/auth/oauth/authorize?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $state = session('oauth.login.state');
        $verifier = session('oauth.login.code_verifier');
        $this->assertIsString($state);
        $this->assertNotSame('', $state);
        $this->assertIsString($verifier);
        $this->assertSame($state, $query['state'] ?? null);
        $this->assertSame('S256', $query['code_challenge_method'] ?? null);
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), $query['code_challenge'] ?? null);
        $this->assertArrayNotHasKey('prompt', $query);
        $this->fakeProvider('synthetic-launch', 'Synthetic User', 'synthetic-launch@example.test', verifier: $verifier);

        $this->get('/oauth/callback?'.http_build_query(['state' => $state, 'code' => 'synthetic-code']))
            ->assertRedirect('/dashboard');

        $this->assertAuthenticated();
        $this->assertNull(session('oauth.login.state'));
        // The token, the person, and their season code redemptions.
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/api/reconciliation/code-redemptions')
            && str_contains($request->url(), 'subject=synthetic-launch'));
    }

    public function test_an_already_signed_in_entry_opens_dashboard_without_another_flow(): void
    {
        Http::fake();

        $this->actingAs(User::factory()->create())->get('/login')->assertRedirect('/dashboard');

        $this->assertNull(session('oauth.login.state'));
        $this->assertNull(session('oauth.login.code_verifier'));
        Http::assertNothingSent();
    }

    public function test_a_signed_in_entry_keeps_only_a_same_site_intended_page(): void
    {
        $this->actingAs(User::factory()->create())->get('/login?redirect=/dashboard?from=launcher')
            ->assertRedirect('/dashboard?from=launcher');

        $this->get('/login?redirect=https://untrusted.example.test/')->assertRedirect('/dashboard');
        $this->assertNull(session('oauth.login.state'));
    }

    public function test_an_explicit_reauthentication_still_starts_a_provider_flow(): void
    {
        $requirement = new AuthenticationRequirement(forceLogin: true, maxAge: 0);
        $response = $this->actingAs(User::factory()->create())
            ->withSession([AuthenticationContext::PENDING_KEY => $requirement->toArray()])
            ->get('/login')->assertRedirect();
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->assertSame('login', $query['prompt'] ?? null);
        $this->assertSame('0', $query['max_age'] ?? null);
        $this->assertSame('S256', $query['code_challenge_method'] ?? null);
        $this->assertNotSame('', session('oauth.login.state'));
        $this->assertNull(session(AuthenticationContext::PENDING_KEY));
    }

    public function test_a_login_policy_refusal_is_not_skipped_by_an_existing_session(): void
    {
        $this->mock(AuthUserPolicy::class)->shouldReceive('canLogin')->andReturnFalse();

        $this->actingAs(User::factory()->create())->get('/login')
            ->assertRedirectContains('https://app.example.test/auth/oauth/authorize?');

        $this->assertNotSame('', session('oauth.login.state'));
    }

    #[DataProvider('invalidCallbacks')]
    public function test_invalid_callback_state_is_refused_before_contacting_the_provider(string $query, bool $started): void
    {
        Http::fake();
        if ($started) {
            $this->withSession(['oauth.login.state' => 'synthetic-state', 'oauth.login.code_verifier' => str_repeat('v', 64)]);
        }

        $this->get('/oauth/callback?'.$query)->assertForbidden();

        $this->assertGuest();
        Http::assertNothingSent();
    }

    /** @return array<string, array{string, bool}> */
    public static function invalidCallbacks(): array
    {
        return [
            'missing' => ['code=synthetic-code', true],
            'mismatched' => ['state=wrong-state&code=synthetic-code', true],
            'unsolicited' => ['state=unsolicited&code=synthetic-code', false],
        ];
    }

    private function assertProviderSignOut(TestResponse $response): void
    {
        $target = 'https://app.example.test/auth/oauth/end-session?client_id=spgp-client&post_logout_redirect_uri='.urlencode(url('/'));
        $response->assertOk()
            ->assertSee('<meta http-equiv="refresh" content="0;url='.e($target).'">', false)
            ->assertSee('href="'.e($target).'"', false);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function test_normal_and_expired_sign_out_end_the_embedded_provider_session(): void
    {
        foreach (['/logout', '/api/logout'] as $path) {
            $this->assertProviderSignOut($this->actingAs(User::factory()->create())->post($path));
            $this->assertGuest();
            $this->assertProviderSignOut($this->post($path));
            $this->assertGuest();
        }
    }

    public function test_expired_session_logout_keeps_request_forgery_protection(): void
    {
        $this->app->bind(PreventRequestForgery::class, static function (Application $app): PreventRequestForgery {
            return new class($app, $app->make(Encrypter::class)) extends PreventRequestForgery
            {
                protected function runningUnitTests(): bool
                {
                    return false;
                }
            };
        });

        foreach (['/logout', '/api/logout'] as $path) {
            $this->assertProviderSignOut($this->withHeaders(['Sec-Fetch-Site' => 'same-origin'])->post($path));
            $this->withHeaders(['Sec-Fetch-Site' => 'cross-site'])->post($path)->assertStatus(419);
        }
    }

    public function test_logout_then_launch_starts_a_new_flow_without_the_previous_local_identity(): void
    {
        $response = $this->actingAs(User::factory()->create())
            ->withSession(['oauth.login.state' => 'old-state', 'oauth.login.code_verifier' => 'old-verifier'])
            ->post('/logout');
        $this->assertProviderSignOut($response);
        $this->assertGuest();

        $this->get('/login')->assertRedirectContains('/auth/oauth/authorize?');

        $this->assertGuest();
        $this->assertNotSame('old-state', session('oauth.login.state'));
        $this->assertNotSame('old-verifier', session('oauth.login.code_verifier'));
    }

    public function test_expired_session_logout_is_local_without_a_configured_provider(): void
    {
        config(['bherila-auth.oauth_client.client_id' => '']);

        $this->post('/logout')->assertRedirect('/');

        $this->assertGuest();
    }

    public function test_a_browser_admission_denial_returns_to_the_embedded_provider_and_clears_cached_applications(): void
    {
        $this->fakeProvider('synthetic-browser-denied', 'Synthetic User', 'synthetic-browser-denied@example.test', emailVerified: false);
        $this->withSession([ProviderApplications::SESSION_KEY => [
            ['key' => 'synthetic-app', 'name' => 'Synthetic Application', 'url' => 'https://app.example.test/login'],
        ]]);

        $this->returnFromProvider()
            ->assertRedirect('https://app.example.test/auth/applications?access_denied=1')
            ->assertSessionMissing(ProviderApplications::SESSION_KEY);

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_a_json_admission_denial_keeps_its_forbidden_response(): void
    {
        $this->fakeProvider('synthetic-json-denied', 'Synthetic User', 'synthetic-json-denied@example.test', emailVerified: false);

        $this->withSession(['oauth.login.state' => 'expected-state', 'oauth.login.code_verifier' => str_repeat('v', 64)])
            ->getJson('/oauth/callback?state=expected-state&code=authorization-code')->assertForbidden();

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    private function returnFromProvider(): TestResponse
    {
        return $this->withSession([
            'oauth.login.state' => 'expected-state',
            'oauth.login.code_verifier' => str_repeat('v', 64),
        ])->get('/oauth/callback?state=expected-state&code=authorization-code');
    }

    private function fakeProvider(string $subject, string $name, string $email, bool $emailVerified = true, ?string $verifier = null): void
    {
        Http::fake(function (Request $request) use ($subject, $name, $email, $emailVerified, $verifier) {
            if (str_ends_with($request->url(), '/oauth/token')) {
                if ($verifier !== null) {
                    $this->assertSame($verifier, $request['code_verifier']);
                }

                return Http::response(['access_token' => 'test-access-token', 'token_type' => 'Bearer'], 200);
            }
            if (str_ends_with($request->url(), '/api/oauth/user')) {
                return Http::response(['sub' => $subject, 'name' => $name, 'email' => $email, 'email_verified' => $emailVerified], 200);
            }
            // Sign-in reads the person's season code redemptions (docs/season-codes.md).
            if (str_contains($request->url(), '/api/reconciliation/code-redemptions')) {
                return Http::response(['contract_version' => 1, 'application' => 'spgp', 'redemptions' => [], 'next_after' => null], 200);
            }

            return Http::response([], 404);
        });
    }
}
