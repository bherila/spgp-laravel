<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Season;
use App\Models\User;
use BWH\Auth\OAuth\Admissions\ApplicationAdmissionsClient;
use BWH\Auth\OAuth\Admissions\ApplicationAdmissionsUnavailable;
use BWH\Auth\OAuth\Admissions\ReferralDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class InviteHistoryController extends Controller
{
    /** Load on demand. Mixing an incomplete provider tree with real roots would give misleading counts. */
    public function tree(Request $request, ApplicationAdmissionsClient $feed, ReferralDirectory $directory): JsonResponse
    {
        $provider = config('bherila-auth.oauth_client.provider');
        abort_unless(filled($provider) && $request->user()->oauth_provider === $provider && filled($request->user()->oauth_subject), 403);

        $after = 0;
        $admissions = [];
        $subjects = [];
        try {
            for ($i = 0; $i < 5; $i++) {
                $page = $feed->page($after, ApplicationAdmissionsClient::MAX_LIMIT);
                foreach ($page->admissions as $entry) {
                    // The provider promises one first admission per subject.
                    abort_if(isset($admissions[$entry->subject]), 503, 'Inconsistent admission history.');
                    $admissions[$entry->subject] = $entry;
                    $subjects[$entry->subject] = $entry->subject;
                    if ($entry->invitedBy !== null) {
                        $subjects[$entry->invitedBy] = $entry->invitedBy;
                    }
                }
                if ($page->nextAfter === null) {
                    break;
                }
                $after = $page->nextAfter;
            }
            abort_if($page->nextAfter !== null, 422, 'The full admission history is too large to display here.');

            $members = User::query()->where('oauth_provider', $provider)->whereIn('oauth_subject', array_values($subjects))
                ->orderBy('id')->get(['id', 'first_name', 'last_name', 'oauth_subject', 'oauth_provider'])
                ->filter(fn (User $user) => $user->oauth_provider === $provider && isset($subjects[$user->oauth_subject]))
                ->map(fn (User $user) => ['id' => $user->id, 'subject' => $user->oauth_subject, 'label' => $user->name ?: 'Member #'.$user->id])
                ->values()->all();

            $rows = $directory->members($admissions, $members);
        } catch (ApplicationAdmissionsUnavailable|\UnexpectedValueException|\InvalidArgumentException) {
            return response()->json(['message' => 'Unable to verify the invitation tree. Try again later.'], 503);
        }

        $result = [];
        foreach ($rows as $index => $row) {
            $entry = $admissions[$members[$index]['subject']] ?? null;
            $result[] = [...$row, 'source' => $entry?->source, 'admitted_at' => $entry?->admittedAt->format(DATE_ATOM)];
        }

        return response()->json(['members' => $result])->header('Cache-Control', 'private, no-store');
    }

    /** Include archived legacy codes. No code text, email, provider subject or payload leaves this endpoint. */
    public function redemptions(Request $request): JsonResponse
    {
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $legacy = DB::table('invite_code_user as redemption')
            ->join('invite_codes as code', 'code.id', '=', 'redemption.invite_code_id')
            ->selectRaw("'legacy' AS source, redemption.id, redemption.user_id, code.season_id, redemption.created_at AS recorded_at");
        $current = DB::table('season_code_redemptions')
            ->selectRaw("'provider' AS source, id, user_id, season_id, redeemed_at AS recorded_at");
        $rows = DB::query()->fromSub($current->unionAll($legacy), 'history')
            ->orderByDesc('recorded_at')->orderBy('source')->orderByDesc('id')
            ->simplePaginate(50, ['*'], 'page', (int) ($input['page'] ?? 1));
        $users = User::query()->whereKey($rows->pluck('user_id'))->get(['id', 'first_name', 'last_name'])->keyBy('id');
        $seasons = Season::withTrashed()->whereKey($rows->pluck('season_id'))->get(['id', 'pass_name', 'pass_year'])->keyBy('id');

        return response()->json([
            'records' => $rows->map(static fn ($row): array => [
                'id' => $row->id,
                'source' => $row->source,
                'label' => $users->get($row->user_id)?->name ?: 'Member #'.$row->user_id,
                'season' => $seasons->get($row->season_id)?->display_name ?? 'Unknown season',
                'recorded_at' => $row->recorded_at === null ? null : Carbon::parse($row->recorded_at)->toAtomString(),
            ]),
            'more' => $rows->hasMorePages(),
        ])->header('Cache-Control', 'private, no-store');
    }
}
