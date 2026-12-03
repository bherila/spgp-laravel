<?php

namespace App\Console\Commands;

use App\Services\SeasonCodes\SeasonCodeRedemptions;
use BWH\Auth\OAuth\Admissions\ApplicationAdmissionsUnavailable;
use Illuminate\Console\Command;

/**
 * Reads the identity provider's invite-code redemptions onward from the last read and records
 * the seasons they give (docs/season-codes.md). Does nothing while season codes live here.
 */
class SyncSeasonCodeRedemptions extends Command
{
    protected $signature = 'spgp:sync-season-code-redemptions';

    protected $description = 'Record the seasons people redeemed at the identity provider';

    public function handle(SeasonCodeRedemptions $redemptions): int
    {
        if (! SeasonCodeRedemptions::atProvider()) {
            $this->components->info('Season codes live in this application (SPGP_PROVIDER_INVITE_CODES is off).');

            return self::SUCCESS;
        }

        try {
            $read = $redemptions->syncFeed();
        } catch (ApplicationAdmissionsUnavailable $unavailable) {
            $this->components->error("The provider's redemptions could not be read ({$unavailable->reason}).");

            return self::FAILURE;
        }

        $this->components->info("Read {$read} redemption(s).");

        return self::SUCCESS;
    }
}
