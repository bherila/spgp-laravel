<?php

namespace App\Support;

use App\Models\User;
use BWH\Auth\OAuth\Login\RelyingPartyAccounts;
use BWH\Auth\OAuth\OAuthIdentity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * How a provider identity maps to an account here. Accounts are bound by provider and
 * subject, never by address (the package's rule).
 *
 * Admission is the provider's grant of this application: the provider's authorize endpoint
 * refuses anyone not granted it. So a first sign-in by a granted identity creates the account
 * (someone an administrator added in /auth/admin/users, say). Invite-code registration creates
 * the account first and binds it, so its first sign-in finds it.
 */
class EmbeddedProviderAccounts extends RelyingPartyAccounts
{
    /** @return Builder<Model> */
    public function query(): Builder
    {
        return User::query();
    }

    /**
     * The provider's single name becomes first and last name: the last word is the last name.
     *
     * @return array<string, mixed>
     */
    public function newAccountAttributes(OAuthIdentity $identity): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $identity->name) ?? '');
        $space = mb_strrpos($name, ' ');

        return [
            'first_name' => Str::limit($space === false ? $name : mb_substr($name, 0, $space), 255, ''),
            'last_name' => Str::limit($space === false ? '' : mb_substr($name, $space + 1), 255, ''),
            'email' => $identity->email,
            'email_verified_at' => $identity->emailVerified === true ? now() : null,
            // Never used: sign-in resolves on the subject, and local credentials are gone.
            'password' => Hash::make(Str::random(64)),
        ];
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
