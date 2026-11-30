<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Auth\ProviderRegistration;
use App\Support\SignIn;
use Illuminate\Console\Command;

/**
 * Finishes provider registration for accounts registered here whose provider identity was
 * not created at the time (an outage or a timeout). Each retry repeats the identical request,
 * which the provider answers with the same subject, so running it again is harmless.
 */
class RegisterPendingIdentities extends Command
{
    protected $signature = 'spgp:register-pending-identities';

    protected $description = 'Create the provider identity for registered accounts that have none yet';

    public function handle(ProviderRegistration $registration): int
    {
        if (! SignIn::embedded()) {
            $this->components->info('Local sign-in: there is no provider to register with.');

            return self::SUCCESS;
        }

        $failed = 0;
        User::query()->whereNotNull('registration_id')->whereNull('oauth_subject')->orderBy('id')
            ->each(function (User $user) use ($registration, &$failed): void {
                if (! $registration->register($user)) {
                    $failed++;
                }
            });

        if ($failed > 0) {
            $this->components->warn("{$failed} account(s) are still waiting for the provider.");

            return self::FAILURE;
        }

        $this->components->info('No account is waiting for the provider.');

        return self::SUCCESS;
    }
}
