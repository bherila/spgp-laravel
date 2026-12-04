<?php

use App\Models\User;
use App\Support\EmbeddedProviderAccounts;

// The identity provider embedded at /auth owns passwords, emailed codes, passkeys and recovery,
// so this application serves none of the package's credential endpoints.
$providerUrl = rtrim((string) env('APP_URL'), '/').'/'.trim((string) env('AUTH_MANAGER_EMBEDDED_PREFIX', 'auth'), '/');

return [
    'routes' => [
        'enabled' => false,
        'prefix' => 'api',
        'middleware' => ['web'],
        'passkeys' => false,
        'password_resets' => false,
        'change_password' => false,
        'confirm_password' => false,
        'two_factor' => false,
    ],

    // Sign-in through the embedded provider. OAUTH_PROVIDER names the
    // provider in every account binding: it is chosen once and never changed.
    'oauth_client' => [
        'provider' => env('OAUTH_PROVIDER', 'spgp'),
        'base_url' => env('OAUTH_PROVIDER_URL', $providerUrl),
        'client_id' => env('OAUTH_CLIENT_ID'),
        'client_secret' => env('OAUTH_CLIENT_SECRET'),
        'redirect_uri' => env('OAUTH_REDIRECT_URI', rtrim((string) env('APP_URL'), '/').'/oauth/callback'),
        'scope' => env('OAUTH_SCOPE', 'identity:read'),
        'authorize_path' => '/oauth/authorize',
        'token_path' => '/oauth/token',
        'identity_path' => '/api/oauth/user',
        'end_session_path' => '/oauth/end-session',
        'application_launcher_path' => '/applications',
        'issuer' => env('OAUTH_PROVIDER_ISSUER'),
        'authorization_response_iss' => env('OAUTH_AUTHORIZATION_RESPONSE_ISS', 'when_present'),
        'pending_flow_ttl' => 1800,
        'pending_flow_cache_store' => env('BHERILA_AUTH_OAUTH_PENDING_FLOW_CACHE_STORE'),
        'metadata_cache_seconds' => 3600,
        'servers' => [],
    ],

    // The provider admits people (a season invite code redeemed at /auth/codes, or an
    // administrator in its directory); their first sign-in here creates the account
    // (docs/season-codes.md).
    'oauth_login' => [
        'accounts' => EmbeddedProviderAccounts::class,
        'reuse_existing_session' => true,
        'redirect_denied_to_provider' => true,
        // The provider proves an address with the code it emails after a password, so a
        // sign-in it reports unverified is refused before any account is touched.
        'refuse_unverified_email' => (bool) env('BHERILA_AUTH_OAUTH_REFUSE_UNVERIFIED_EMAIL', true),
        'require_verified_email' => (bool) env('BHERILA_AUTH_OAUTH_REQUIRE_VERIFIED_EMAIL', false),
    ],

    'migrations' => [
        'drop_tables_on_rollback' => false,
    ],

    // The identity provider's directory administration (/auth/admin/users) manages who
    // administers this application through delegated access (contract v3,
    // App\Services\Auth\DelegatedApplicationAccess). Off until configured; see docs/embedded-auth.md.
    'delegated_access' => [
        'enabled' => env('DELEGATED_ACCESS_ENABLED', false),
        'writes_enabled' => env('DELEGATED_ACCESS_WRITES_ENABLED', false),
        'issuer' => env('DELEGATED_ACCESS_ISSUER', $providerUrl),
        'endpoint' => env('DELEGATED_ACCESS_ENDPOINT', rtrim((string) env('APP_URL'), '/').'/application-access'),
        'application' => env('DELEGATED_ACCESS_APPLICATION', 'spgp'),
        'public_keys' => env('DELEGATED_ACCESS_PUBLIC_KEYS', ''),
        'oauth_provider' => env('OAUTH_PROVIDER', 'spgp'),
        'nonce_connection' => env('DELEGATED_ACCESS_NONCE_CONNECTION'),
        'receipt_connection' => env('DELEGATED_ACCESS_RECEIPT_CONNECTION', env('DELEGATED_ACCESS_NONCE_CONNECTION')),
        'path' => '/application-access',
        'per_minute' => 120,
    ],

    'audit' => [
        // 'null' discards events; 'database' persists them to the package audit table.
        'driver' => env('BHERILA_AUTH_AUDIT_DRIVER', 'database'),
        'table' => 'auth_audit_log',
        'routes_enabled' => env('BHERILA_AUTH_AUDIT_ROUTES', false),
        'retention_days' => env('BHERILA_AUTH_AUDIT_RETENTION_DAYS'),
        'admin_ability' => env('BHERILA_AUTH_AUDIT_ADMIN_ABILITY'),
    ],

    'two_factor' => [
        'table' => 'auth_two_factor_attempts',
        'expires_minutes' => 15,
        'allow_test_code' => env('BHERILA_AUTH_ALLOW_TEST_2FA_CODE', false),
        'test_code_environments' => ['local', 'testing'],
        'test_code' => '999999',
        'mail_subject' => env('BHERILA_AUTH_TWO_FACTOR_MAIL_SUBJECT', 'Verify your login - :app'),
        'login_url' => env('BHERILA_AUTH_LOGIN_URL', '/login'),
        'session_user_key' => 'bherila_auth_2fa_user_id',
        'session_remember_key' => 'bherila_auth_2fa_remember',
    ],

    'passkeys' => [
        'table' => 'auth_passkeys',
        'rp_name' => env('WEBAUTHN_RP_NAME', env('APP_NAME', 'App')),
        'allowed_origins' => array_filter(array_map('trim', explode(',', env('WEBAUTHN_ALLOWED_ORIGINS', '')))),
        'timeout' => 60000,
        'resident_key' => env('WEBAUTHN_RESIDENT_KEY', 'preferred'),
        'user_verification' => env('WEBAUTHN_USER_VERIFICATION', 'preferred'),
    ],

    'users' => [
        'model' => config('auth.providers.users.model', User::class),
        'name_attribute' => 'name',
        'email_attribute' => 'email',
        'force_change_password_attribute' => null,
    ],

    'oauth_resource_server' => [
        'introspection_endpoint' => env('OAUTH_INTROSPECTION_ENDPOINT'),
        'client_id' => env('OAUTH_INTROSPECTION_CLIENT_ID'),
        'client_secret' => env('OAUTH_INTROSPECTION_CLIENT_SECRET'),
        'issuer' => env('OAUTH_RESOURCE_ISSUER'),
        'resource' => env('OAUTH_RESOURCE_URI'),
        'timeout_seconds' => (int) env('OAUTH_INTROSPECTION_TIMEOUT_SECONDS', 5),
    ],
];
