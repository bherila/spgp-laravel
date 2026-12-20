<?php

namespace Tests\Feature\Auth;

use BWH\AuthManager\Embedded\EmbeddedContext;
use BWH\AuthManager\Models\IdentityProvider;
use BWH\AuthManager\Models\SignInRule;
use BWH\AuthManager\Services\Federation\FederatedSignIn;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\EmbeddedAuthTestCase;

class EmbeddedFederationTest extends EmbeddedAuthTestCase
{
    public function test_preferred_federation_keeps_local_methods_and_uses_the_mounted_callback_for_an_exact_domain(): void
    {
        Http::preventStrayRequests();
        config([
            'auth-manager.federation.enabled' => true,
            'auth-manager.federation.allowed_issuers' => ['https://accounts.example.test'],
            'auth-manager.federation.client_secrets' => ['example' => 'synthetic'],
        ]);
        app(EmbeddedContext::class)->run(function (): void {
            $provider = IdentityProvider::query()->forceCreate([
                'key' => 'example', 'display_name' => 'Example Directory', 'type' => 'auth_manager',
                'issuer' => 'https://accounts.example.test', 'client_id' => 'sample', 'enabled' => true,
                'client_secret_reference' => 'example', 'callback_issuer_policy' => 'when_present',
            ]);
            $rule = SignInRule::query()->forceCreate([
                'identity_provider_id' => $provider->id, 'enabled' => true, 'mode' => 'preferred',
                'upstream_prompt' => 'confirm', 'fallback_mode' => 'always', 'fallback_methods' => ['passkey'],
                'refresh_window_days' => 7,
            ]);
            DB::table('sign_in_rule_domains')->insert(['sign_in_rule_id' => $rule->id, 'domain' => 'example.test', 'alias' => false]);
            $this->assertSame(self::ORIGIN.'/auth/login/federation/example/callback', FederatedSignIn::callbackUrl($provider));
        });

        foreach (['person@example.test' => true, 'person@sub.example.test' => false] as $email => $matched) {
            $start = $this->freshRequest()->post('/auth/login/continue', ['email' => $email])->assertRedirect('/auth/login');
            $cookie = $start->getCookie('auth_manager_session');
            $this->assertNotNull($cookie);
            $login = $this->freshRequest()->withCookie('auth_manager_session', $cookie->getValue())->get('/auth/login')->assertOk();
            $login->assertSee('id="password-login-form"', false)->assertSee('id="passkey-login-mount"', false);
            if ($matched) {
                $login->assertSee('Continue with Example Directory');
            } else {
                $login->assertDontSee('Continue with Example Directory');
            }
        }
        $this->assertDatabaseCount('auth_manager_linked_identities', 0);
        $this->assertGuest('web');
        Http::assertNothingSent();
    }
}
