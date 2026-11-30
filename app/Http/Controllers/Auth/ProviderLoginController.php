<?php

namespace App\Http\Controllers\Auth;

use BWH\Auth\Http\Controllers\RelyingPartyLoginController;
use BWH\Auth\OAuth\OAuthIdentity;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign-in and sign-out through the provider embedded at /auth (AUTH_SIGN_IN=embedded). The
 * provider checks passwords, emailed codes and passkeys; this application binds the result
 * to an account by provider and subject (App\Support\EmbeddedProviderAccounts).
 */
class ProviderLoginController extends RelyingPartyLoginController
{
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
