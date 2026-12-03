<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use App\Services\SeasonCodes\SeasonCodeRedemptions;
use BWH\Auth\Http\Controllers\RelyingPartyLoginController;
use BWH\Auth\OAuth\OAuthIdentity;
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
    protected function landingUrl(Request $request, Authenticatable $account): string
    {
        return '/dashboard';
    }

    /**
     * Records the seasons this person redeemed at the provider (docs/season-codes.md), so a first
     * sign-in after redeeming a code there lands with the season. A provider outage never stops
     * the sign-in: the scheduled feed read catches up.
     */
    protected function afterSignIn(Request $request, Authenticatable $account, OAuthIdentity $identity): void
    {
        if ($account instanceof User && SeasonCodeRedemptions::atProvider()) {
            app(SeasonCodeRedemptions::class)->syncFor($account);
        }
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
