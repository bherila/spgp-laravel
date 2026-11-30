<?php

namespace App\Console\Commands;

use App\Support\SignIn;
use Illuminate\Console\Command;

/**
 * Prints the cached sign-in mode, so the deploy script knows whether to migrate the
 * embedded provider. With --assert-deployable it also fails an embedded installation whose
 * provider signing keys are missing or kept under storage/: the deploy replaces storage/
 * with the release's copy (rsync --delete), so keys there would not survive a deploy.
 */
class SignInMode extends Command
{
    protected $signature = 'spgp:sign-in-mode {--assert-deployable : Fail when embedded sign-in could not survive a deploy}';

    protected $description = 'Print the sign-in mode: local or embedded';

    public function handle(): int
    {
        $mode = SignIn::mode();

        if ($this->option('assert-deployable') && $mode === SignIn::EMBEDDED) {
            $problems = $this->deployProblems();
            foreach ($problems as $problem) {
                $this->components->error($problem);
            }
            if ($problems !== []) {
                return self::FAILURE;
            }
        }

        $this->line($mode);

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function deployProblems(): array
    {
        $configured = config('auth-manager-embedded.keys_path');
        if (! is_string($configured) || $configured === '') {
            return ['AUTH_MANAGER_EMBEDDED_KEYS_PATH must name a directory outside the application; the default is under storage/.'];
        }

        $keys = rtrim($configured, '/');
        $storage = rtrim(storage_path(), '/');
        $resolved = realpath($keys) ?: $keys;
        if ($resolved === $storage || str_starts_with($resolved.'/', $storage.'/')
            || str_starts_with($resolved.'/', rtrim(base_path(), '/').'/')) {
            return ["The provider signing keys ({$keys}) are inside the deployed application, which each deploy replaces."];
        }

        $missing = array_values(array_filter(['oauth-private.key', 'oauth-public.key'], fn (string $file): bool => ! is_file($keys.'/'.$file)));

        return $missing === [] ? [] : ['Missing provider signing key(s) in '.$keys.': '.implode(', ', $missing).'. Run passport:keys once.'];
    }
}
