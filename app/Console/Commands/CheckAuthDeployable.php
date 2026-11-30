<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Fails a deploy whose identity provider signing keys are missing or kept inside the
 * application. The deploy replaces storage/ with the release's copy (rsync --delete), so keys
 * there would not survive it. See docs/embedded-auth.md.
 */
class CheckAuthDeployable extends Command
{
    protected $signature = 'spgp:check-auth-deployable';

    protected $description = 'Fail when the identity provider signing keys could not survive a deploy';

    public function handle(): int
    {
        $configured = config('auth-manager-embedded.keys_path');
        if (! is_string($configured) || $configured === '') {
            return $this->refuse('AUTH_MANAGER_EMBEDDED_KEYS_PATH must name a directory outside the application; the default is under storage/.');
        }

        $keys = rtrim($configured, '/');
        $resolved = realpath($keys) ?: $keys;
        foreach ([storage_path(), base_path()] as $inside) {
            if ($resolved === rtrim($inside, '/') || str_starts_with($resolved.'/', rtrim($inside, '/').'/')) {
                return $this->refuse("The provider signing keys ({$keys}) are inside the deployed application, which each deploy replaces.");
            }
        }

        $missing = array_values(array_filter(['oauth-private.key', 'oauth-public.key'], fn (string $file): bool => ! is_file($keys.'/'.$file)));
        if ($missing !== []) {
            return $this->refuse('Missing provider signing key(s) in '.$keys.': '.implode(', ', $missing).'. Run passport:keys once.');
        }

        $this->components->info('The provider signing keys live outside the deployed application.');

        return self::SUCCESS;
    }

    private function refuse(string $problem): int
    {
        $this->components->error($problem);

        return self::FAILURE;
    }
}
