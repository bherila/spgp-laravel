<?php

/*
| The embedded identity provider (bherila/auth-manager), mounted at /auth. It is
| registered only when AUTH_SIGN_IN=embedded (App\Providers\EmbeddedAuthServiceProvider);
| under local sign-in nothing is mounted. Its people, sessions, keys and tables are its
| own: the tables live in this database under the auth_manager_ prefix. See
| docs/embedded-auth.md.
*/

return [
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

    // auth-manager:import-host-identities moves this application's local accounts into the
    // provider once, at cutover. The users table has no disabled, soft-delete or forced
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
        'required_host_config' => ['auth.sign_in' => 'embedded'],
    ],

    'config' => [
        'bherila-auth' => [
            // The provider's own audit and two-factor tables. MariaDB foreign-key names are
            // schema-wide, so these logical names stay distinct from this application's
            // auth_audit_log and auth_two_factor_attempts.
            'audit' => ['table' => 'audit_log', 'routes_enabled' => false, 'admin_ability' => null],
            'two_factor' => ['table' => 'two_factor_attempts'],
        ],
    ],
];
