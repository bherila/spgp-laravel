<?php

namespace App\Console\Commands;

use App\Models\InviteCode;
use App\Models\User;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInviteCodes;
use Illuminate\Console\Command;

/**
 * Moves the season invite codes still in use from the invite_codes table to the identity
 * provider, once, at the deploy that made provider codes the only kind (docs/season-codes.md,
 * "At the next deploy"). Until then those codes admit nobody. Each moves with the same
 * text, the uses it has left and its season as the payload, and is archived here. A preview
 * unless --apply. Codes that cannot move (no season, used up, or text the provider does not
 * accept) are listed and left alone; the people who already redeemed any code keep its season.
 */
class MoveInviteCodesToProvider extends Command
{
    protected $signature = 'spgp:move-invite-codes-to-provider
        {--actor= : The id of the administrator (bound to the provider) the provider records as creating them}
        {--apply : Create them at the provider and archive them here}';

    protected $description = 'Move the season invite codes still in use to the identity provider';

    public function handle(ApplicationInviteCodes $codes): int
    {
        $actor = User::query()->find((int) $this->option('actor'));
        if (! $actor instanceof User || ! $actor->isAdmin() || ! is_string($actor->oauth_subject) || $actor->oauth_subject === '') {
            $this->components->error('Give --actor: the id of an administrator who has signed in through the provider.');

            return self::FAILURE;
        }

        $rows = [];
        $failed = 0;
        $moved = 0;
        foreach (InviteCode::query()->withCount('users')->orderBy('id')->get() as $code) {
            $remaining = max(0, $code->max_number_of_uses - (int) $code->users_count);
            $problem = match (true) {
                $code->season_id === null => 'no season',
                $remaining === 0 => 'used up',
                preg_match('/^[A-Z0-9]{6,32}$/D', strtoupper((string) preg_replace('/[\s-]+/', '', $code->invite_code))) !== 1 => 'not 6 to 32 letters and digits',
                $remaining > ApplicationInviteCodes::MAX_USES => 'more uses than the provider allows',
                default => null,
            };
            $outcome = $problem === null ? 'moves' : "stays: {$problem}";

            if ($problem === null && $this->option('apply')) {
                try {
                    $created = $codes->createCode($actor->oauth_subject, $remaining, $code->invite_code, "Invite code #{$code->id}", null, ['season_id' => $code->season_id]);
                    $code->delete();
                    $outcome = "moved: provider code {$created->code->id}";
                    $moved++;
                } catch (ApplicationInvitationException $refused) {
                    $outcome = "failed: {$refused->error->value}";
                    $failed++;
                }
            }

            $rows[] = [$code->id, $code->season_id ?? '-', "{$code->users_count}/{$code->max_number_of_uses}", $outcome];
        }

        $this->table(['Code', 'Season', 'Used', 'Outcome'], $rows);
        if (! $this->option('apply')) {
            $this->components->info('Preview only: run again with --apply to move them.');

            return self::SUCCESS;
        }
        $this->components->info("Moved {$moved} code(s).");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
