<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\InviteCode;
use App\Models\Season;
use App\Models\User;
use App\Services\PassRequests\AdminPassRequestService;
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
 * Season invite codes, which live at the identity provider (docs/season-codes.md): they are
 * created and revoked there, with the season as the code's payload. Codes left in this
 * application's invite_codes table are listed as legacy: they admit nobody, and can only be
 * archived. The seasons people were given through them still count.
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
            'providerApplicationsUrl' => route('auth-manager.admin.applications', [], false),
            'seasons' => $passRequests->seasons($request->user()),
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
     * Create a season code at the provider. Its text is shown this once: the provider keeps only
     * its hash.
     */
    public function store(Request $request): JsonResponse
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

        return response()->json([...$this->providerRow($created->code, collect([$season->id => $season])), 'invite_code' => $created->plaintext], 201);
    }

    /**
     * Archive (soft delete) a legacy code from the invite_codes table. It admits nobody either
     * way; archiving only takes it off the list. People keep the season it gave them.
     */
    public function archive(int $id): JsonResponse
    {
        $inviteCode = InviteCode::findOrFail($id);
        $inviteCode->delete();

        return response()->json(['message' => 'Invite code archived successfully']);
    }

    /**
     * Revoke one of the provider's season codes. Nobody can redeem it afterwards; people who
     * already did keep its season.
     */
    public function revokeAtProvider(Request $request, int $id): JsonResponse
    {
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

    /**
     * The codes to list, and why the provider's could not be read.
     *
     * @return array{0: list<array<string, mixed>>, 1: string|null}
     */
    private function rows(User $admin, bool $includeArchived): array
    {
        $local = $this->localCodes($includeArchived)->map(fn (InviteCode $code): array => [...$code->toArray(), 'source' => 'local'])->all();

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
