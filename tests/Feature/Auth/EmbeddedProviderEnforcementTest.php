<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use BWH\Auth\OAuth\Session\ProviderIdentityEnforcement;
use BWH\AuthManager\Embedded\EmbeddedContext;
use Illuminate\Testing\TestResponse;
use Tests\Support\EmbeddedAuthTestCase;

/**
 * Provider identity enforcement is this application's, as a relying party. The embedded
 * provider reads the same .env, and enforcement switched on there made its authorization
 * server demand a relying-party binding from its own people, so no sign-in could complete.
 */
class EmbeddedProviderEnforcementTest extends EmbeddedAuthTestCase
{
    private ?string $providerCookie = null;

    protected function extraEnvironment(): array
    {
        return ['BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED' => 'true'];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth-manager.sign_in.code_after_password' => false]);
        $this->registerClient();
        $this->artisan('bherila-auth:provider-identity-cutover', ['action' => 'record'])->assertSuccessful();
    }

    public function test_the_provider_still_authorizes_this_application_with_enforcement_on(): void
    {
        [$person, $client] = $this->grantedClient();

        $this->providerBrowser('GET', '/auth/login')->assertOk();
        $this->providerBrowser('POST', '/auth/login', ['email' => $person->email, 'password' => self::PASSWORD])->assertRedirect();
        $this->assertAuthenticatedAs($person, 'auth-manager');

        $this->providerBrowser('GET', '/auth/oauth/authorize?'.http_build_query([
            'client_id' => (string) $client->getKey(),
            'redirect_uri' => self::ORIGIN.'/oauth/callback',
            'response_type' => 'code',
            'scope' => 'identity:read',
            'state' => 'state-value',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 64), true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]))->assertRedirectContains(self::ORIGIN.'/oauth/callback?code=');
    }

    public function test_enforcement_stays_on_for_this_application_and_off_inside_the_provider(): void
    {
        $this->assertTrue(app(ProviderIdentityEnforcement::class)->enabled());
        $this->assertFalse(app(EmbeddedContext::class)->run(fn (): bool => app(ProviderIdentityEnforcement::class)->configured()));

        // A bound account signed in without a verified provider session is signed out here.
        $this->actingAs(User::factory()->create(['oauth_provider' => 'spgp', 'oauth_subject' => '41']));
        $this->get('/dashboard')->assertRedirect();
        $this->assertGuest('web');
    }

    /** @param  array<string, mixed>  $data */
    private function providerBrowser(string $method, string $path, array $data = []): TestResponse
    {
        $this->freshRequest();
        if ($this->providerCookie !== null) {
            $this->withCookie('auth_manager_session', $this->providerCookie);
        }
        $response = $this->call($method, $path, $data, $this->prepareCookiesForRequest());
        $cookie = $response->getCookie('auth_manager_session');
        if ($cookie !== null) {
            $this->providerCookie = (string) $cookie->getValue();
        }

        return $response;
    }
}
