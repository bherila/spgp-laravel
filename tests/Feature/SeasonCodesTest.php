<?php

namespace Tests\Feature;

use App\Models\InviteCode;
use App\Models\Season;
use App\Models\SeasonCodeRedemption;
use App\Models\User;
use App\Services\SeasonCodes\SeasonCodeRedemptions;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\Testing\FakeApplicationInviteCodes;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Season codes kept by the identity provider (docs/season-codes.md). */
class SeasonCodesTest extends TestCase
{
    use RefreshDatabase;

    private FakeApplicationInviteCodes $codes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        config([
            'bherila-auth.oauth_client.provider' => 'spgp',
            'bherila-auth.oauth_client.base_url' => 'https://app.example.test/auth',
            'bherila-auth.oauth_client.client_id' => 'spgp-client',
            'bherila-auth.oauth_client.client_secret' => 'spgp-secret',
        ]);
        $this->codes = FakeApplicationInviteCodes::swap($this->app);
    }

    private function person(string $subject = '41', bool $admin = false): User
    {
        return User::factory()->create(['is_admin' => $admin])->forceFill(['oauth_provider' => 'spgp', 'oauth_subject' => $subject]);
    }

    /** A season too far ahead to be listed unless someone was given it. */
    private function laterSeason(): Season
    {
        return Season::factory()->create(['start_date' => now()->addYear(), 'early_spring_deadline' => now()->addYear()->addMonth(),
            'final_deadline' => now()->addYear()->addMonths(2)]);
    }

    private function seasonCode(Season $season, int $uses = 5): string
    {
        return $this->codes->createCode('1', $uses, payload: ['season_id' => $season->id])->plaintext;
    }

    /** @param list<array<string, mixed>> $redemptions */
    private static function feed(array $redemptions, ?int $nextAfter = null): array
    {
        return ['contract_version' => 1, 'application' => 'spgp', 'redemptions' => $redemptions, 'next_after' => $nextAfter];
    }

    private static function redemption(int $id, string $subject, int $codeId, ?array $payload): array
    {
        return ['id' => $id, 'subject' => $subject, 'code_id' => $codeId, 'redeemed_at' => '2026-12-03T10:00:00+00:00', 'payload' => $payload];
    }

    public function test_redeeming_a_code_on_the_dashboard_gives_its_season(): void
    {
        $user = tap($this->person())->save();
        $season = $this->laterSeason();
        $code = $this->seasonCode($season);

        $this->actingAs($user)->postJson('/api/dashboard/redeem-invite', ['invite_code' => strtolower($code)])
            ->assertOk()->assertJsonPath('season.id', $season->id)
            ->assertJsonPath('message', 'Invite code redeemed successfully! You now have access to '.$season->display_name);

        $this->codes->assertRedeemed(1, '41');
        $this->assertDatabaseHas('season_code_redemptions', ['user_id' => $user->id, 'season_id' => $season->id, 'provider_code_id' => 1]);
        $this->actingAs($user)->getJson('/dashboard')->assertOk()->assertJsonFragment(['id' => $season->id]);
    }

    public function test_redeeming_it_again_spends_nothing_and_says_so(): void
    {
        $user = tap($this->person())->save();
        $season = $this->laterSeason();
        $code = $this->seasonCode($season, 1);
        $this->actingAs($user)->postJson('/api/dashboard/redeem-invite', ['invite_code' => $code])->assertOk();

        $this->actingAs($user)->postJson('/api/dashboard/redeem-invite', ['invite_code' => $code])
            ->assertOk()->assertJsonPath('message', 'You already have access to '.$season->display_name.'.');

        $this->assertSame(1, SeasonCodeRedemption::query()->count());
    }

    public function test_an_unknown_or_used_up_code_is_one_answer(): void
    {
        $user = tap($this->person())->save();
        $code = $this->seasonCode($this->laterSeason(), 1);
        $this->codes->redeem('99', $code);

        $this->actingAs($user)->postJson('/api/dashboard/redeem-invite', ['invite_code' => $code])
            ->assertStatus(422)->assertJsonPath('message', 'Invalid invite code.');
        $this->actingAs($user)->postJson('/api/dashboard/redeem-invite', ['invite_code' => 'NOSUCHCODE'])
            ->assertStatus(422)->assertJsonPath('message', 'Invalid invite code.');
        $this->assertSame(0, SeasonCodeRedemption::query()->count());
    }

    public function test_a_provider_outage_is_not_reported_as_a_bad_code(): void
    {
        $user = tap($this->person())->save();
        $this->codes->refuseNext(ApplicationInvitationError::Unavailable);

        $this->actingAs($user)->postJson('/api/dashboard/redeem-invite', ['invite_code' => 'ANYCODE1'])->assertStatus(503);
    }

    public function test_someone_not_yet_bound_to_the_provider_is_asked_to_sign_in_again(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/dashboard/redeem-invite', ['invite_code' => 'ANYCODE1'])->assertStatus(409);
        $this->codes->assertNothingRequested();
    }

    public function test_a_persons_redemptions_at_the_provider_are_recorded_once(): void
    {
        $user = tap($this->person())->save();
        $season = $this->laterSeason();
        // A new response per request: the client streams the body, so a shared one reads empty the second time.
        Http::fake(['https://app.example.test/auth/api/reconciliation/code-redemptions*' => fn () => Http::response(self::feed([
            self::redemption(7, '41', 3, ['season_id' => $season->id]),
            self::redemption(8, '41', 4, ['season_id' => 999999]),
            self::redemption(9, '41', 5, null),
        ]))]);
        $redemptions = app(SeasonCodeRedemptions::class);

        $this->assertTrue($redemptions->syncFor($user));
        $this->assertTrue($redemptions->syncFor($user));

        $this->assertSame([[$season->id, 3, 7]], SeasonCodeRedemption::query()->get()
            ->map(fn (SeasonCodeRedemption $row): array => [$row->season_id, $row->provider_code_id, $row->provider_redemption_id])->all());
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'subject=41'));
    }

    public function test_the_dashboards_record_learns_the_feeds_redemption_id(): void
    {
        $user = tap($this->person())->save();
        $season = $this->laterSeason();
        app(SeasonCodeRedemptions::class)->record($user, 3, ['season_id' => $season->id], now());
        Http::fake(['*' => Http::response(self::feed([self::redemption(7, '41', 3, ['season_id' => $season->id])]))]);

        app(SeasonCodeRedemptions::class)->syncFor($user);

        $this->assertSame(7, SeasonCodeRedemption::query()->sole()->provider_redemption_id);
    }

    public function test_an_unreadable_feed_never_stops_anything(): void
    {
        $user = tap($this->person())->save();
        Http::fake(['*' => Http::response('', 500)]);

        $this->assertFalse(app(SeasonCodeRedemptions::class)->syncFor($user));
        $this->assertSame(0, SeasonCodeRedemption::query()->count());
    }

    public function test_the_feed_is_read_onward_and_skips_people_without_an_account(): void
    {
        $user = tap($this->person())->save();
        $season = $this->laterSeason();
        Http::fake(['*' => Http::sequence()
            ->push(self::feed([self::redemption(7, '41', 3, ['season_id' => $season->id]), self::redemption(8, '77', 3, ['season_id' => $season->id])]))
            ->push(self::feed([]))]);

        $this->artisan('spgp:sync-season-code-redemptions')->assertSuccessful();
        $this->artisan('spgp:sync-season-code-redemptions')->assertSuccessful();

        $this->assertSame([$user->id], SeasonCodeRedemption::query()->pluck('user_id')->all());
        $this->assertSame(8, Cache::get(SeasonCodeRedemptions::CURSOR_KEY));
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'after=8'));
    }

    public function test_an_administrator_creates_a_season_code_at_the_provider_and_sees_it_once(): void
    {
        $admin = tap($this->person('42', true))->save();
        $season = $this->laterSeason();

        $created = $this->actingAs($admin)->postJson('/api/admin/invites', ['season_id' => $season->id, 'invite_code' => 'Spring-2027', 'max_number_of_uses' => 25])
            ->assertCreated()->assertJsonPath('source', 'provider')->assertJsonPath('invite_code', 'Spring-2027')
            ->assertJsonPath('season.id', $season->id);

        $code = $this->codes->codes('42')[0];
        $this->assertSame(['season_id' => $season->id], $code->payload);
        $this->assertSame(25, $code->maxUses);

        $list = $this->actingAs($admin)->getJson('/api/admin/invites/list')->assertOk()->json();
        $this->assertSame('SPRI…', $list[0]['invite_code']);
        $this->assertNotContains('Spring-2027', array_column($list, 'invite_code'));
        $this->assertSame($created->json('id'), $list[0]['id']);
    }

    public function test_a_taken_code_is_a_form_error(): void
    {
        $admin = tap($this->person('42', true))->save();
        $season = $this->laterSeason();
        $this->codes->createCode('42', 1, 'SPRING2027');

        $this->actingAs($admin)->postJson('/api/admin/invites', ['season_id' => $season->id, 'invite_code' => 'spring 2027', 'max_number_of_uses' => 1])
            ->assertStatus(422)->assertJsonValidationErrors('invite_code');
    }

    public function test_legacy_codes_are_listed_and_only_archived(): void
    {
        $admin = tap($this->person('42', true))->save();
        $legacy = InviteCode::create(['season_id' => $this->laterSeason()->id, 'invite_code' => 'OLDCODE1', 'max_number_of_uses' => 3]);

        $list = $this->actingAs($admin)->getJson('/api/admin/invites/list')->assertOk()->json();
        $this->assertSame([['local', $legacy->id]], array_map(fn (array $row): array => [$row['source'], $row['id']], $list));

        // Neither edited nor restored: there is no route for either.
        $this->actingAs($admin)->putJson("/api/admin/invites/{$legacy->id}", ['max_number_of_uses' => 9])->assertStatus(405);
        $this->actingAs($admin)->deleteJson("/api/admin/invites/{$legacy->id}")->assertOk();
        $this->assertSoftDeleted($legacy);
        $this->actingAs($admin)->postJson("/api/admin/invites/{$legacy->id}/restore")->assertNotFound();
        $this->assertSoftDeleted($legacy);
    }

    public function test_an_administrator_revokes_a_provider_code(): void
    {
        $admin = tap($this->person('42', true))->save();
        $code = $this->codes->createCode('42', 3, payload: ['season_id' => $this->laterSeason()->id]);

        $this->actingAs($admin)->postJson("/api/admin/invites/provider/{$code->code->id}/revoke")
            ->assertOk()->assertJsonPath('status', 'revoked');
        $this->actingAs($admin)->postJson('/api/admin/invites/provider/99/revoke')->assertNotFound();

        $this->assertSame([], $this->actingAs($admin)->getJson('/api/admin/invites/list')->json());
        $this->assertCount(1, $this->actingAs($admin)->getJson('/api/admin/invites/list?include_archived=1')->json());
    }

    public function test_people_who_are_not_administrators_cannot_manage_codes(): void
    {
        $user = tap($this->person())->save();

        $this->actingAs($user)->postJson('/api/admin/invites', ['season_id' => 1, 'max_number_of_uses' => 1])->assertForbidden();
        $this->actingAs($user)->postJson('/api/admin/invites/provider/1/revoke')->assertForbidden();
        $this->codes->assertNothingRequested();
    }

    public function test_registration_sends_people_to_the_providers_code_page(): void
    {
        $this->get('/register?code=SPRING2027')->assertRedirect('https://app.example.test/auth/codes?code=SPRING2027');
        $this->post('/register', ['invite_code' => 'SPRING2027'])->assertStatus(405);
        $this->assertSame(0, User::query()->count());
    }

    public function test_a_legacy_code_is_not_redeemed_here(): void
    {
        $user = tap($this->person())->save();
        $legacy = InviteCode::create(['season_id' => $this->laterSeason()->id, 'invite_code' => 'OLDCODE1', 'max_number_of_uses' => 3]);

        // The dashboard asks the provider, which has never heard of it.
        $this->actingAs($user)->postJson('/api/dashboard/redeem-invite', ['invite_code' => 'OLDCODE1'])
            ->assertStatus(422)->assertJsonPath('message', 'Invalid invite code.');

        $this->assertSame(0, $legacy->users()->count());
        $this->assertSame(0, SeasonCodeRedemption::query()->count());
    }

    public function test_people_keep_the_seasons_legacy_codes_gave_them_after_the_codes_are_archived(): void
    {
        $user = tap($this->person())->save();
        $season = $this->laterSeason();
        $legacy = InviteCode::create(['season_id' => $season->id, 'invite_code' => 'OLDCODE1', 'max_number_of_uses' => 3]);
        $legacy->users()->attach($user->id);

        $this->actingAs($user)->getJson('/dashboard')->assertOk()->assertJsonFragment(['id' => $season->id]);

        // Moving it to the provider archives it, as an administrator can.
        $legacy->delete();

        $this->actingAs($user)->getJson('/dashboard')->assertOk()->assertJsonFragment(['id' => $season->id]);
        $this->actingAs(tap($this->person('43'))->save())->getJson('/dashboard')->assertOk()->assertJsonMissing(['id' => $season->id]);
    }

    public function test_moving_legacy_codes_previews_then_moves_what_can_move(): void
    {
        $admin = tap($this->person('42', true))->save();
        $season = $this->laterSeason();
        $movable = InviteCode::create(['season_id' => $season->id, 'invite_code' => 'MOVEME01', 'max_number_of_uses' => 3]);
        $movable->users()->attach(User::factory()->create()->id);
        $short = InviteCode::create(['season_id' => $season->id, 'invite_code' => 'ABC', 'max_number_of_uses' => 3]);
        $usedUp = InviteCode::create(['season_id' => $season->id, 'invite_code' => 'USEDUP01', 'max_number_of_uses' => 1]);
        $usedUp->users()->attach(User::factory()->create()->id);

        $this->artisan('spgp:move-invite-codes-to-provider', ['--actor' => $admin->id])->assertSuccessful();
        $this->codes->assertNothingRequested();

        $this->artisan('spgp:move-invite-codes-to-provider', ['--actor' => $admin->id, '--apply' => true])->assertSuccessful();

        $moved = $this->codes->codes('42');
        $this->assertCount(1, $moved);
        $this->assertSame([2, ['season_id' => $season->id]], [$moved[0]->maxUses, $moved[0]->payload]);
        $this->assertSoftDeleted($movable);
        $this->assertNotSoftDeleted($short);
        $this->assertNotSoftDeleted($usedUp);
        $this->assertSame(1, $this->codes->redeem('43', 'moveme01')->codeId);
    }

    public function test_moving_needs_an_administrator_bound_to_the_provider(): void
    {
        $this->artisan('spgp:move-invite-codes-to-provider', ['--actor' => User::factory()->admin()->create()->id])->assertFailed();
    }
}
