<?php

namespace App\Support;

use App\Models\User;
use BWH\Auth\OAuth\Login\RelyingPartyAccounts;
use BWH\Auth\OAuth\OAuthIdentity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * How a provider identity maps to an account here. Accounts are bound by provider and
 * subject, never by address (the package's rule). They come only from the invite-code
 * registration or the one-time import, so a sign-in for an unknown subject is refused
 * rather than creating an account.
 */
class EmbeddedProviderAccounts extends RelyingPartyAccounts
{
    /** @return Builder<Model> */
    public function query(): Builder
    {
        return User::query();
    }

    public function provisionsNewAccounts(): bool
    {
        return false;
    }

    /**
     * The provider owns the address; first and last names stay this application's own
     * (`name` is generated from them). An address another account still holds is not
     * adopted, and never locks out the account bound by subject.
     *
     * @return array<string, mixed>
     */
    public function refreshedAttributes(Model $account, OAuthIdentity $identity): array
    {
        $verified = $identity->emailVerified === true ? ['email_verified_at' => $account->getAttribute('email_verified_at') ?? now()] : [];

        if (strcasecmp((string) $account->getAttribute('email'), $identity->email) === 0) {
            return $verified;
        }

        $held = User::query()->where('email', $identity->email)->whereKeyNot($account->getKey())->exists();

        return $held ? [] : ['email' => $identity->email, 'email_verified_at' => $identity->emailVerified === true ? now() : null];
    }

    /** Only the address is refreshed, so it is all a concurrent sign-in must agree on. */
    public function assertsSameProfile(Model $account, OAuthIdentity $identity): bool
    {
        return strcasecmp((string) $account->getAttribute('email'), $identity->email) === 0;
    }
}
