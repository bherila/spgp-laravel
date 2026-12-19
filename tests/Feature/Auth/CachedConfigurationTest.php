<?php

namespace Tests\Feature\Auth;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Production caches its configuration (the deploy runs config:cache, then
 * spgp:check-auth-deployable). Once cached, Laravel no longer reads .env, so anything that
 * decides from env() outside a config file sees null. These run real artisan processes: one
 * caches the configuration with APP_URL set, the next starts without it, as a web request does.
 */
class CachedConfigurationTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/spgp-cached-config-'.Str::uuid();
        (new Filesystem)->ensureDirectoryExists($this->directory.'/keys', 0700);
        foreach (['oauth-private.key', 'oauth-public.key'] as $file) {
            file_put_contents($this->directory.'/keys/'.$file, 'placeholder');
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_deploy_protects_the_configuration_before_the_next_provider_check(): void
    {
        $deploy = file_get_contents(base_path('.github/workflows/deploy.yml'));
        $protect = '(umask 077 && "$PHP_BIN" artisan config:cache)'."\n".'chmod 600 bootstrap/cache/config.php';
        $beforeCheck = Str::before($deploy, '"$PHP_BIN" artisan spgp:check-auth-deployable');
        $this->assertNotSame($deploy, $beforeCheck);
        $this->assertStringContainsString($protect, preg_replace('/^[ ]+/m', '', $beforeCheck));
    }

    public function test_the_provider_loads_from_a_cached_configuration_with_no_environment(): void
    {
        $this->artisanProcess(['config:cache'], [
            'APP_ENV' => 'production',
            'APP_URL' => 'https://spgp.example.test',
            'AUTH_MANAGER_OAUTH_ISSUER' => 'https://spgp.example.test/auth',
            'AUTH_MANAGER_EMBEDDED_KEYS_PATH' => $this->directory.'/keys',
        ]);
        $this->assertFileExists($this->directory.'/config.php');
        chmod($this->directory.'/config.php', 0600);

        // As after the deploy: the configuration is cached and nothing is in the environment.
        $check = $this->artisanProcess(['spgp:check-auth-deployable'], ['APP_URL' => false, 'AUTH_MANAGER_OAUTH_ISSUER' => false, 'AUTH_MANAGER_EMBEDDED_KEYS_PATH' => false]);
        $this->assertStringContainsString('outside the deployed application', $check->getOutput());

        $routes = $this->artisanProcess(['route:list', '--path=auth/login', '--json'], ['APP_URL' => false, 'AUTH_MANAGER_OAUTH_ISSUER' => false, 'AUTH_MANAGER_EMBEDDED_KEYS_PATH' => false]);
        $this->assertNotSame([], json_decode($routes->getOutput(), true), 'The provider routes are mounted.');
    }

    public function test_the_provider_is_not_registered_without_an_application_url(): void
    {
        // Composer's package:discover at build time has no environment.
        $original = [$_ENV['APP_URL'] ?? null, $_SERVER['APP_URL'] ?? null, getenv('APP_URL')];
        unset($_ENV['APP_URL'], $_SERVER['APP_URL']);
        putenv('APP_URL');

        try {
            $this->assertFalse((require config_path('auth-manager-embedded.php'))['enabled']);
        } finally {
            [$env, $server, $put] = $original;
            if ($env !== null) {
                $_ENV['APP_URL'] = $env;
            }
            if ($server !== null) {
                $_SERVER['APP_URL'] = $server;
            }
            if ($put !== false) {
                putenv('APP_URL='.$put);
            }
        }

        $this->assertTrue((require config_path('auth-manager-embedded.php'))['enabled']);
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string|false>  $environment  false removes an inherited variable
     */
    private function artisanProcess(array $arguments, array $environment): Process
    {
        $process = new Process([PHP_BINARY, base_path('artisan'), ...$arguments, '--no-interaction'], base_path(), [
            'APP_CONFIG_CACHE' => $this->directory.'/config.php',
            ...$environment,
        ]);
        $process->mustRun();

        return $process;
    }
}
