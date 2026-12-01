<?php

/*
| The embedded identity provider (bherila/auth-manager), mounted at /auth and registered by
| App\Providers\EmbeddedAuthServiceProvider. Its people, sessions, keys and tables are its
| own: the tables live in this database under the auth_manager_ prefix. See
| docs/embedded-auth.md.
*/

return [
    // Whether App\Providers\EmbeddedAuthServiceProvider registers the provider. Composer's
    // package:discover boots the application at build time with no environment, where the
    // provider would refuse to boot without the HTTPS issuer it derives from APP_URL. Decided
    // here rather than in the service provider so config:cache keeps the answer: once the
    // configuration is cached, .env is not read and env() returns null.
    'enabled' => is_string(env('APP_URL')) && env('APP_URL') !== '',

    'prefix' => env('AUTH_MANAGER_EMBEDDED_PREFIX', 'auth'),

    'name' => env('AUTH_MANAGER_EMBEDDED_NAME'),

    'database' => [
        'connection' => env('AUTH_MANAGER_EMBEDDED_DB_CONNECTION'),
        'table_prefix' => env('AUTH_MANAGER_EMBEDDED_TABLE_PREFIX', 'auth_manager_'),
    ],

    'session' => [
        'cookie' => env('AUTH_MANAGER_EMBEDDED_SESSION_COOKIE', 'auth_manager_session'),
        'driver' => env('AUTH_MANAGER_EMBEDDED_SESSION_DRIVER'),
        'lifetime' => env('AUTH_MANAGER_EMBEDDED_SESSION_LIFETIME'),
    ],

    'well_known' => (bool) env('AUTH_MANAGER_EMBEDDED_WELL_KNOWN', true),

    'keys_path' => env('AUTH_MANAGER_EMBEDDED_KEYS_PATH'),

    // auth-manager:import-host-identities moved this application's local accounts into the
    // provider once, at the 2026-11-30 cutover. Kept so a rerun verifies that import. The users table has no disabled, soft-delete or forced
    // password-change columns, so those are stated as absent. `name` is the generated
    // first-plus-last-name column.
    'host_import' => [
        'connection' => env('AUTH_MANAGER_HOST_IMPORT_CONNECTION'),
        'model' => null,
        'table' => null,
        'columns' => [
            'id' => 'id',
            'name' => 'name',
            'email' => 'email',
            'password' => 'password',
            'email_verified_at' => 'email_verified_at',
            'disabled' => null,
            'deleted_at' => null,
            'password_change_required' => null,
            'provider' => 'oauth_provider',
            'subject' => 'oauth_subject',
        ],
        'ledger_table' => 'local_identity_migrations',
        'passkeys' => [
            'table' => null,
            'columns' => [
                'id' => 'id',
                'user_id' => 'user_id',
                'credential_id' => 'credential_id',
                'credential_id_hash' => 'credential_id_hash',
                'public_key' => 'public_key',
                'counter' => 'counter',
                'rp_id' => 'rp_id',
                'transports' => 'transports',
            ],
        ],
        'required_host_config' => [],
    ],

    'config' => [
        'bherila-auth' => [
            // The provider's own audit and two-factor tables. MariaDB foreign-key names are
            // schema-wide, so these logical names stay distinct from this application's
            // auth_audit_log and auth_two_factor_attempts.
            'audit' => ['table' => 'audit_log', 'routes_enabled' => false, 'admin_ability' => null],
            'two_factor' => ['table' => 'two_factor_attempts'],
            // Provider identity enforcement is this application's, as a relying party
            // (BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED in config/bherila-auth.php). The provider
            // reads the same .env; enforcement there makes its authorization server demand a
            // relying-party binding from its own people, and every sign-in fails.
            'provider_identity' => ['enabled' => false],
        ],
    ],
];
