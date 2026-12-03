<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\InviteCode;
use App\Models\Season;
use App\Models\User;
use App\Services\PassRequests\AdminPassRequestService;
use App\Services\SeasonCodes\SeasonCodeRedemptions;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationNotFound;
use BWH\Auth\OAuth\Invitations\ApplicationInviteCodeInvalid;
use BWH\Auth\OAuth\Invitations\ApplicationInviteCodes;
use BWH\Auth\OAuth\Invitations\InviteCode as ProviderCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Season invite codes. While they live here (the invite_codes table) this creates, edits,
 * archives and restores them. Once they live at the identity provider (docs/season-codes.md) new
 * codes are created and revoked there, with the season as the code's payload, and the codes from
 * the table are listed as legacy: they no longer admit anyone, but archiving them still works.
 */
class InviteCodeController extends Controller
{
    /**
     * Display the invite codes admin page.
     */
    public function index(Request $request, AdminPassRequestService $passRequests): View
    {
        [$codes, $providerError] = $this->rows($request->user(), false);

        return view('admin.invites', ['pageData' => [
            'inviteCodes' => $codes,
            'seasons' => $passRequests->seasons($request->user()),
            'atProvider' => SeasonCodeRedemptions::atProvider(),
            'providerError' => $providerError,
        ]]);
    }

    /**
     * Get all invite codes as JSON.
     */
    public function list(Request $request): JsonResponse
    {
        [$codes, $providerError] = $this->rows($request->user(), $request->boolean('include_archived', false));
        if ($providerError !== null) {
            return response()->json(['message' => $providerError, 'codes' => $codes], 503);
        }

        return response()->json($codes);
    }

    /**
     * Store a new invite code: at the provider once season codes live there.
     */
    public function store(Request $request): JsonResponse
    {
        if (SeasonCodeRedemptions::atProvider()) {
            return $this->storeAtProvider($request);
        }

        $validated = $request->validate([
            'season_id' => ['required', 'exists:seasons,id'],
            'invite_code' => ['required', 'string', 'max:255', 'unique:invite_codes'],
            'max_number_of_uses' => ['required', 'integer', 'min:1'],
        ]);

        $inviteCode = InviteCode::create($validated);

        return response()->json($inviteCode->load('season'), 201);
    }

    /**
     * Update an existing invite code.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        if (SeasonCodeRedemptions::atProvider()) {
            return response()->json(['message' => 'Codes from before season codes moved to the identity provider can only be archived.'], 409);
        }

        $inviteCode = InviteCode::withTrashed()->findOrFail($id);

        $validated = $request->validate([
            'season_id' => ['sometimes', 'exists:seasons,id'],
            'invite_code' => ['sometimes', 'string', 'max:255', 'unique:invite_codes,invite_code,'.$id],
            'max_number_of_uses' => ['sometimes', 'integer', 'min:1'],
        ]);

        $inviteCode->update($validated);

        return response()->json($inviteCode->load('season'));
    }

    /**
     * Archive (soft delete) an invite code.
     */
    public function archive(int $id): JsonResponse
    {
        $inviteCode = InviteCode::findOrFail($id);
        $inviteCode->delete();

        return response()->json(['message' => 'Invite code archived successfully']);
    }

    /**
     * Restore a soft-deleted invite code.
     */
    public function restore(int $id): JsonResponse
    {
        if (SeasonCodeRedemptions::atProvider()) {
            return response()->json(['message' => 'Codes from before season codes moved to the identity provider can only be archived.'], 409);
        }

        $inviteCode = InviteCode::withTrashed()->findOrFail($id);
        $inviteCode->restore();

        return response()->json($inviteCode->load('season'));
    }

    /**
     * Revoke one of the provider's season codes. Nobody can redeem it afterwards; people who
     * already did keep its season.
     */
    public function revokeAtProvider(Request $request, int $id): JsonResponse
    {
        if (! SeasonCodeRedemptions::atProvider()) {
            abort(404);
        }
        $actor = $this->actor($request->user());
        if ($actor instanceof JsonResponse) {
            return $actor;
        }

        try {
            $code = app(ApplicationInviteCodes::class)->revokeCode($actor, $id);
        } catch (ApplicationInvitationNotFound) {
            abort(404);
        } catch (ApplicationInvitationException $failed) {
            return $this->unavailable($failed);
        }

        return response()->json($this->providerRow($code, $this->seasons(collect([$code]))));
    }

    private function storeAtProvider(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'season_id' => ['required', 'integer', Rule::exists('seasons', 'id')],
            // Left blank, the provider makes one up. Letters and digits; dashes and spaces are ignored.
            'invite_code' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9 -]+$/'],
            'max_number_of_uses' => ['required', 'integer', 'min:1', 'max:'.ApplicationInviteCodes::MAX_USES],
            'expires_at' => ['nullable', 'date', 'after:now', 'before:+5 years'],
        ]);
        $actor = $this->actor($request->user());
        if ($actor instanceof JsonResponse) {
            return $actor;
        }
        $season = Season::query()->findOrFail($validated['season_id']);

        try {
            $created = app(ApplicationInviteCodes::class)->createCode($actor, (int) $validated['max_number_of_uses'],
                $validated['invite_code'] ?? null, $season->display_name,
                isset($validated['expires_at']) ? now()->parse($validated['expires_at']) : null, ['season_id' => $season->id]);
        } catch (ApplicationInviteCodeInvalid) {
            return response()->json(['message' => 'That code is taken or not 6 to 32 letters and digits.',
                'errors' => ['invite_code' => ['That code is taken or not 6 to 32 letters and digits.']]], 422);
        } catch (ApplicationInvitationException $failed) {
            return $this->unavailable($failed);
        }

        // The code's text is shown this once: the provider keeps only its hash.
        return response()->json([...$this->providerRow($created->code, collect([$season->id => $season])), 'invite_code' => $created->plaintext], 201);
    }

    /**
     * The codes to list, and why the provider's could not be read.
     *
     * @return array{0: list<array<string, mixed>>, 1: string|null}
     */
    private function rows(User $admin, bool $includeArchived): array
    {
        $local = $this->localCodes($includeArchived)->map(fn (InviteCode $code): array => [...$code->toArray(), 'source' => 'local'])->all();
        if (! SeasonCodeRedemptions::atProvider()) {
            return [$local, null];
        }

        $actor = $this->actor($admin);
        if ($actor instanceof JsonResponse) {
            return [$local, 'Sign out and sign in again to manage the identity provider\'s codes.'];
        }
        try {
            $codes = collect(app(ApplicationInviteCodes::class)->codes($actor))
                ->filter(fn (ProviderCode $code): bool => $includeArchived || $code->status !== 'revoked');
        } catch (ApplicationInvitationException $failed) {
            Log::warning('The identity provider\'s season codes could not be listed.', ['error' => $failed->error->value]);

            return [$local, 'The identity provider\'s codes could not be read. Try again later.'];
        }
        $seasons = $this->seasons($codes);

        return [[...$codes->map(fn (ProviderCode $code): array => $this->providerRow($code, $seasons))->values()->all(), ...$local], null];
    }

    /** @return Collection<int, InviteCode> */
    private function localCodes(bool $includeArchived): Collection
    {
        $query = InviteCode::query();

        if ($includeArchived) {
            $query->withTrashed();
        }

        return $query->with(['season'])
            ->withCount('users as usage_count')
            ->orderBy('created_at', 'desc')
            ->get()
            ->toBase();
    }

    /**
     * @param  Collection<array-key, ProviderCode>  $codes
     * @return Collection<int, Season>
     */
    private function seasons(Collection $codes): Collection
    {
        $ids = $codes->map(fn (ProviderCode $code): mixed => $code->payload['season_id'] ?? null)->filter(fn (mixed $id): bool => is_int($id))->unique();

        return Season::query()->withTrashed()->whereIn('id', $ids->all())->get()->keyBy('id')->toBase();
    }

    /**
     * One provider code in the shape the page lists codes in. Its text is never known after it is
     * created, so the code shows its first four characters.
     *
     * @param  Collection<int, Season>  $seasons
     * @return array<string, mixed>
     */
    private function providerRow(ProviderCode $code, Collection $seasons): array
    {
        $seasonId = $code->payload['season_id'] ?? null;

        return [
            'id' => $code->id,
            'source' => 'provider',
            'season_id' => is_int($seasonId) ? $seasonId : null,
            'season' => is_int($seasonId) ? $seasons->get($seasonId) : null,
            'invite_code' => $code->hint.'…',
            'label' => $code->label,
            'max_number_of_uses' => $code->maxUses,
            'usage_count' => $code->uses,
            'status' => $code->status,
            'expires_at' => $code->expiresAt?->format(DATE_ATOM),
            'deleted_at' => $code->revokedAt?->format(DATE_ATOM),
            'created_at' => $code->createdAt?->format(DATE_ATOM),
            'updated_at' => $code->createdAt?->format(DATE_ATOM),
        ];
    }

    /** The administrator's subject at the provider, which signs for them; a refusal when they have none. */
    private function actor(User $admin): string|JsonResponse
    {
        return is_string($admin->oauth_subject) && $admin->oauth_subject !== ''
            ? $admin->oauth_subject
            : response()->json(['message' => 'Sign out and sign in again to manage the identity provider\'s codes.'], 409);
    }

    private function unavailable(ApplicationInvitationException $failed): JsonResponse
    {
        Log::warning('A season code request to the identity provider failed.', ['error' => $failed->error->value]);

        return response()->json(['message' => 'The identity provider could not do that right now. Try again later.'], 503);
    }
}
