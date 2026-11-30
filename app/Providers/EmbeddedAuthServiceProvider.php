<?php

namespace App\Providers;

use App\Support\SignIn;
use BWH\AuthManager\Providers\EmbeddedServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * The installed identity provider stays inert until AUTH_SIGN_IN=embedded. Package
 * discovery is off for it and for Passport (composer.json extra.laravel.dont-discover),
 * so under local sign-in nothing is mounted at /auth and Passport never boots.
 */
class EmbeddedAuthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! SignIn::embedded()) {
            return;
        }

        $this->app->register(EmbeddedServiceProvider::class);

        // SQLite index names are database-wide, so the provider's users table must not
        // reuse names such as users_email_unique. MariaDB indexes are table-scoped, and
        // prefixing its longer names would pass its 64-character identifier limit.
        config(['database.connections.auth-manager.prefix_indexes' => config('database.connections.auth-manager.driver') === 'sqlite']);
    }
}
