<?php

namespace App\Support;

/** The identity provider embedded at /auth, which owns sign-in, passwords and passkeys. */
final class IdentityProvider
{
    /** Where a person manages their password and passkeys. */
    public static function settingsUrl(): string
    {
        return self::url('/settings');
    }

    /** The provider's directory administration, where administrators manage people. */
    public static function directoryUrl(): string
    {
        return self::url('/admin/users');
    }

    private static function url(string $path): string
    {
        return rtrim((string) config('bherila-auth.oauth_client.base_url'), '/').$path;
    }
}
