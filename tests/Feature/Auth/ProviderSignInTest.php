<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use BWH\Auth\Http\Middleware\RequireActiveProviderSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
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

        $this->returnFromProvider()->assertForbidden();

        $this->assertSame(0, User::count());
        $this->assertGuest();
    }

    public function test_both_sign_out_routes_end_the_session(): void
    {
        foreach (['/logout', '/api/logout'] as $path) {
            $this->actingAs(User::factory()->create(['oauth_provider' => 'spgp', 'oauth_subject' => (string) random_int(1000, 9999)]));

            $this->post($path)->assertRedirect();

            $this->assertGuest();
        }
    }

    public function test_every_web_route_ends_sessions_the_provider_has_ended(): void
    {
        $this->assertContains(RequireActiveProviderSession::class, $this->app['router']->getMiddlewareGroups()['web']);
    }

    private function returnFromProvider(): TestResponse
    {
        return $this->withSession([
            'oauth.login.state' => 'expected-state',
            'oauth.login.code_verifier' => str_repeat('v', 64),
        ])->get('/oauth/callback?state=expected-state&code=authorization-code');
    }

    private function fakeProvider(string $subject, string $name, string $email, bool $emailVerified = true): void
    {
        Http::fake(function (Request $request) use ($subject, $name, $email, $emailVerified) {
            if (str_ends_with($request->url(), '/oauth/token')) {
                return Http::response(['access_token' => 'test-access-token', 'token_type' => 'Bearer'], 200);
            }
            if (str_ends_with($request->url(), '/api/oauth/user')) {
                return Http::response(['sub' => $subject, 'name' => $name, 'email' => $email, 'email_verified' => $emailVerified], 200);
            }

            return Http::response([], 404);
        });
    }
}
