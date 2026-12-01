<?php

namespace App\Http\Controllers\Auth;

use BWH\Auth\Contracts\AuthUserPolicy;
use BWH\Auth\Http\Controllers\RelyingPartyLoginController;
use BWH\Auth\OAuth\OAuthClient;
use BWH\Auth\OAuth\OAuthIdentity;
use BWH\Auth\OAuth\Session\AuthenticationContext;
use BWH\Auth\Support\IntendedUrl;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign-in and sign-out through the provider embedded at /auth. The
 * provider checks passwords, emailed codes and passkeys; this application binds the result
 * to an account by provider and subject (App\Support\EmbeddedProviderAccounts).
 */
class ProviderLoginController extends RelyingPartyLoginController
{
    public function redirect(Request $request, OAuthClient $oauth): Response
    {
        $account = $this->sessionGuard()->user();
        if ($account !== null && app(AuthUserPolicy::class)->canLogin($account, $request)
            && ! $request->session()->has(AuthenticationContext::PENDING_KEY)) {
            if ($this->returnParameter !== null) {
                IntendedUrl::remember($request, $this->returnParameter);
            }

            return redirect()->intended($this->landingUrl($request, $account));
        }

        return parent::redirect($request, $oauth);
    }

    protected function landingUrl(Request $request, Authenticatable $account): string
    {
        return '/dashboard';
    }

    /** Accounts are admitted by invite code, never by a first sign-in. */
    protected function unknownIdentityResponse(Request $request, OAuthIdentity $identity): Response
    {
        return redirect()->route('register')->withErrors([
            'invite_code' => 'There is no account here for that sign-in yet. Register with your invite code first.',
        ]);
    }

    protected function afterSignOutUrl(Request $request): string
    {
        return url('/');
    }
}
