<?php

namespace App\Providers;

use BWH\AuthManager\Providers\EmbeddedServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the identity provider embedded at /auth. Package discovery is off for it and for
 * Passport (composer.json extra.laravel.dont-discover), so it is registered here, first.
 */
class EmbeddedAuthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Composer's package:discover boots the application at build time, before any
        // environment exists (CI and the deploy job's composer install). The provider refuses
        // to boot without its HTTPS issuer, which derives from APP_URL, so it is registered only
        // where the environment configures one. spgp:check-auth-deployable fails a deploy where
        // it is not loaded.
        if (! is_string(env('APP_URL')) || env('APP_URL') === '') {
            return;
        }

        $this->app->register(EmbeddedServiceProvider::class);

        // SQLite index names are database-wide, so the provider's users table must not
        // reuse names such as users_email_unique. MariaDB indexes are table-scoped, and
        // prefixing its longer names would pass its 64-character identifier limit.
        config(['database.connections.auth-manager.prefix_indexes' => config('database.connections.auth-manager.driver') === 'sqlite']);
    }
}
