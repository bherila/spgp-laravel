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

    /** The provider's page for redeeming an invite code, with the code filled in when one is given. */
    public static function codesUrl(mixed $code = null): string
    {
        $code = is_string($code) ? trim($code) : '';

        return self::url('/codes').($code !== '' && strlen($code) <= 64 ? '?'.http_build_query(['code' => $code]) : '');
    }

    private static function url(string $path): string
    {
        return rtrim((string) config('bherila-auth.oauth_client.base_url'), '/').$path;
    }
}
