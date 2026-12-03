<?php

namespace App\Services\SeasonCodes;

use App\Models\Season;
use App\Models\SeasonCodeRedemption;
use App\Models\User;
use BWH\Auth\OAuth\Admissions\ApplicationAdmissionsClient;
use BWH\Auth\OAuth\Admissions\ApplicationAdmissionsUnavailable;
use BWH\Auth\OAuth\Admissions\ApplicationCodeRedemption;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The seasons people have through the identity provider's invite codes (docs/season-codes.md).
 *
 * A season code is a provider invite code whose payload is `{"season_id": <id>}`. The provider
 * admits whoever redeems it and records each person once per code, wherever they redeemed it:
 * at the provider's /auth/codes page, through an invitation the code emailed them, or on the
 * dashboard here. This keeps one row per person and code, from three places that may overlap:
 * the dashboard's own redemption, a person's redemptions read at sign-in, and the whole feed read
 * every few minutes. Each is idempotent, so the order they arrive in does not matter.
 */
final class SeasonCodeRedemptions
{
    /** Where the feed was last read up to. Losing it only means reading the feed again. */
    public const CURSOR_KEY = 'season-codes:redemption-cursor';

    public function __construct(private ApplicationAdmissionsClient $admissions) {}

    /** Whether season codes live at the provider (config/season-codes.php). */
    public static function atProvider(): bool
    {
        return (bool) config('season-codes.provider');
    }

    /**
     * The season a code's payload names, if it is one here.
     *
     * @param  array<string, mixed>|null  $payload
     */
    public static function season(?array $payload): ?Season
    {
        $id = $payload['season_id'] ?? null;

        return is_int($id) && $id > 0 ? Season::query()->find($id) : null;
    }

    /**
     * Record that a person redeemed a provider code. Returns the season it gives, or null when its
     * payload names no season here (nothing is recorded).
     *
     * @param  array<string, mixed>|null  $payload
     */
    public function record(User $user, int $codeId, ?array $payload, DateTimeInterface $redeemedAt, ?int $redemptionId = null): ?Season
    {
        $season = self::season($payload);
        if ($season === null) {
            return null;
        }

        $row = SeasonCodeRedemption::query()->createOrFirst(
            ['user_id' => $user->id, 'provider_code_id' => $codeId],
            ['season_id' => $season->id, 'provider_redemption_id' => $redemptionId, 'redeemed_at' => Carbon::instance($redeemedAt)],
        );
        // The dashboard records a redemption before the feed has told us its id.
        if ($redemptionId !== null && $row->provider_redemption_id === null) {
            $row->forceFill(['provider_redemption_id' => $redemptionId, 'redeemed_at' => Carbon::instance($redeemedAt)])->save();
        }

        return $season;
    }

    /**
     * Read one person's redemptions from the provider and record them. False when the provider
     * could not be read (logged); the scheduled feed read catches up.
     */
    public function syncFor(User $user): bool
    {
        if (! is_string($user->oauth_subject) || $user->oauth_subject === '') {
            return false;
        }

        try {
            $redemptions = $this->admissions->redemptionsFor($user->oauth_subject);
        } catch (ApplicationAdmissionsUnavailable $unavailable) {
            Log::warning('Season code redemptions could not be read for a person.', ['user_id' => $user->id, 'reason' => $unavailable->reason]);

            return false;
        }

        foreach ($redemptions as $redemption) {
            $this->recordFeed($user, $redemption);
        }

        return true;
    }

    /**
     * Read the provider's redemption feed onward from where the last read stopped, and record
     * each redemption by someone with an account here. Someone without one yet is recorded at
     * their first sign-in instead ({@see syncFor()}).
     *
     * @return int how many redemptions were read
     *
     * @throws ApplicationAdmissionsUnavailable
     */
    public function syncFeed(int $maxPages = 20): int
    {
        $provider = (string) config('bherila-auth.oauth_client.provider');
        $after = max(0, (int) Cache::get(self::CURSOR_KEY, 0));
        $read = 0;

        for ($pages = 0; $pages < $maxPages; $pages++) {
            $page = $this->admissions->redemptions($after, ApplicationAdmissionsClient::MAX_LIMIT);
            if ($page->redemptions === []) {
                break;
            }

            $users = User::query()->where('oauth_provider', $provider)
                ->whereIn('oauth_subject', array_unique(array_map(fn (ApplicationCodeRedemption $r): string => $r->subject, $page->redemptions)))
                ->get()->keyBy('oauth_subject');
            foreach ($page->redemptions as $redemption) {
                $user = $users->get($redemption->subject);
                if ($user instanceof User) {
                    $this->recordFeed($user, $redemption);
                }
                $after = $redemption->id;
                $read++;
            }
            Cache::forever(self::CURSOR_KEY, $after);

            if ($page->nextAfter === null) {
                break;
            }
        }

        return $read;
    }

    private function recordFeed(User $user, ApplicationCodeRedemption $redemption): void
    {
        $this->record($user, $redemption->codeId, $redemption->payload, $redemption->redeemedAt, $redemption->id);
    }
}
