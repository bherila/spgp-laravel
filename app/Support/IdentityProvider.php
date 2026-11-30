<?php

namespace App\Support;

/** The identity provider embedded at /auth, which owns sign-in, passwords and passkeys. */
final class IdentityProvider
{
    /** Where a person manages their password and passkeys. */
    public static function settingsUrl(): string
    {
        return rtrim((string) config('bherila-auth.oauth_client.base_url'), '/').'/settings';
    }
}
