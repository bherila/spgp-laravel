<?php

namespace Tests\Support;

use BWH\AuthManager\Embedded\EmbeddedContext;
use BWH\AuthManager\Models\User as ProviderUser;
use BWH\AuthManager\Services\OAuthClientGrantService;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * A real provider mounted at /auth, sharing this test's in-memory
 * SQLite database as production shares the MariaDB one: prefixed provider tables beside
 * this application's.
 */
abstract class EmbeddedAuthTestCase extends TestCase
{
    use DatabaseMigrations, WithConsoleEvents;

    protected const ORIGIN = 'http://127.0.0.1:4188';

    protected const PASSWORD = 'correct horse battery staple';

    protected string $keysDirectory;

    /** @var array<string, array{mixed, mixed, string|false}> */
    private array $savedEnvironment = [];

    /**
     * More environment for the application to boot with, as production's .env would set it.
     *
     * @return array<string, string>
     */
    protected function extraEnvironment(): array
    {
        return [];
    }

    protected function setUp(): void
    {
        $this->keysDirectory = sys_get_temp_dir().'/spgp-embedded-'.Str::uuid();
        foreach ([
            'APP_URL' => static::ORIGIN,
            'OAUTH_PROVIDER' => 'spgp',
            'AUTH_MANAGER_OAUTH_ISSUER' => static::ORIGIN.'/auth',
            'AUTH_MANAGER_EMBEDDED_KEYS_PATH' => $this->keysDirectory,
            'AUTH_MANAGER_RECOVERY_HIGH_WATER_PATH' => $this->keysDirectory.'/recovery-high-water.json',
            'AUTH_MANAGER_EMBEDDED_SESSION_DRIVER' => 'database',
            // The import refuses to run without the provider's password-plus-code sign-in.
            'AUTH_MANAGER_REQUIRE_CODE_AFTER_PASSWORD' => 'true',
            'AUTH_MANAGER_ALLOW_CODE_ONLY_SIGN_IN' => 'false',
            ...$this->extraEnvironment(),
        ] as $key => $value) {
            $this->savedEnvironment[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];
            $_ENV[$key] = $_SERVER[$key] = $value;
            putenv($key.'='.$value);
        }

        parent::setUp();

        // A second :memory: PDO would be a second database; share this one.
        $host = DB::connection();
        $provider = DB::connection('auth-manager');
        $this->assertSame('sqlite', $provider->getDriverName());
        $provider->setPdo($host->getPdo());
        $provider->setReadPdo($host->getPdo());
        // SQLite index names are database-wide; MariaDB's are per table. The shared auth
        // package gives some indexes fixed names (passkey_credential_id_hash_unique,
        // provider_remembered_logins_guard_user), and this application's tables and the
        // provider's prefixed ones both carry them, which collides only here. Every host index
        // is renamed for the shared test database; the provider's own names are left as is.
        foreach (DB::select("select name, sql from sqlite_master where type = 'index' and sql is not null and name not like 'host\\_%' escape '\\'") as $index) {
            DB::statement('drop index if exists "'.$index->name.'"');
            DB::statement(str_replace('"'.$index->name.'"', '"host_'.$index->name.'"', $index->sql));
        }
        $this->artisan('auth-manager:migrate', ['--force' => true])->assertSuccessful();

        (new Filesystem)->ensureDirectoryExists($this->keysDirectory, 0700);
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        $this->assertTrue(openssl_pkey_export($key, $private));
        $details = openssl_pkey_get_details($key);
        $this->assertIsArray($details);
        file_put_contents($this->keysDirectory.'/oauth-private.key', $private);
        file_put_contents($this->keysDirectory.'/oauth-public.key', $details['key']);
        chmod($this->keysDirectory.'/oauth-private.key', 0600);
        chmod($this->keysDirectory.'/oauth-public.key', 0600);
    }

    /**
     * Migrate without registering the rollback DatabaseMigrations normally runs at teardown:
     * this application's down() migrations are not written for the renamed test indexes,
     * and the database is wiped instead.
     */
    public function runDatabaseMigrations(): void
    {
        $this->assertDatabaseIsSafeSqlite();
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->app)) {
                $this->assertDatabaseIsSafeSqlite();
                $this->artisan('db:wipe', ['--force' => true])->assertSuccessful();
            }
            // These tests avoid transactions spanning two connections on one PDO, so the
            // next ordinary test must recreate its tables.
            RefreshDatabaseState::$migrated = false;
            RefreshDatabaseState::$inMemoryConnections = [];
            parent::tearDown();
        } finally {
            Passport::$keyPath = null;
            foreach ($this->savedEnvironment as $key => [$env, $server, $process]) {
                if ($env === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $env;
                }
                if ($server === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $server;
                }
                putenv($process === false ? $key : $key.'='.$process);
            }
            (new Filesystem)->deleteDirectory($this->keysDirectory);
        }
    }

    /**
     * A provider person with a password, granted a new client for this application.
     *
     * @return array{ProviderUser, Client, string}
     */
    protected function grantedClient(string $email = 'person@example.test'): array
    {
        return app(EmbeddedContext::class)->run(function () use ($email): array {
            $user = ProviderUser::factory()->create(['email' => $email, 'password' => self::PASSWORD, 'user_role' => 'user']);
            $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('SPGP', [static::ORIGIN.'/oauth/callback']);
            app(OAuthClientGrantService::class)->grant((string) $user->getKey(), (string) $client->getKey());

            return [$user, $client, (string) $client->plain_secret];
        });
    }

    protected function freshRequest(): static
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
        // The redirector holds the previous request's session, including its intended URL.
        $this->app->forgetInstance('redirect');
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];

        return $this;
    }

    /**
     * This application's confidential client at the provider, configured as its relying party.
     *
     * @return array{Client, string}
     */
    protected function registerClient(): array
    {
        [$client, $secret] = app(EmbeddedContext::class)->run(function (): array {
            $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('SPGP', [static::ORIGIN.'/oauth/callback']);

            return [$client, (string) $client->plain_secret];
        });
        config([
            'bherila-auth.oauth_client.client_id' => (string) $client->getKey(),
            'bherila-auth.oauth_client.client_secret' => $secret,
        ]);

        return [$client, $secret];
    }
}
