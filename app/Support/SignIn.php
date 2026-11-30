<?php

namespace App\Support;

/**
 * How people sign in to this installation (AUTH_SIGN_IN): with local credentials checked
 * here, or through the identity provider embedded at /auth, which then owns passwords,
 * emailed codes, passkeys and recovery.
 */
final class SignIn
{
    public const LOCAL = 'local';

    public const EMBEDDED = 'embedded';

    public static function mode(): string
    {
        return config('auth.sign_in') === self::EMBEDDED ? self::EMBEDDED : self::LOCAL;
    }

    public static function embedded(): bool
    {
        return self::mode() === self::EMBEDDED;
    }

    /** Where a person manages their password and passkeys under embedded sign-in. */
    public static function accountSettingsUrl(): ?string
    {
        if (! self::embedded()) {
            return null;
        }

        return rtrim((string) config('bherila-auth.oauth_client.base_url'), '/').'/settings';
    }
}
