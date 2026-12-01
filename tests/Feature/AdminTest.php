<?php

namespace Tests\Feature;

use App\Models\EmailLog;
use App\Models\InviteCode;
use App\Models\PassRequest;
use App\Models\PromoCodeRepository;
use App\Models\Season;
use App\Models\SeasonPassType;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $regularUser;

    private Season $season;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);

        $this->admin = User::factory()->admin()->create();
        $this->regularUser = User::factory()->create();
        $this->season = Season::factory()->create();
    }

    // ============================================================
    // Admin Authorization Tests
    // ============================================================

    // ============================================================
    // Admin User Listing Tests (Bug #1 fix validation)
    // ============================================================

    // ============================================================
    // Admin User CRUD Tests
    // ============================================================

    // ============================================================
    // Admin Pass Request Delete Tests (Bug #2 fix validation)
    // ============================================================

    public function test_admin_can_delete_pass_request(): void
    {
        $passType = SeasonPassType::create([
            'season_id' => $this->season->id,
            'pass_type_name' => 'Adult',
            'sort_order' => 0,
        ]);

        $passRequest = PassRequest::create([
            'user_id' => $this->regularUser->id,
            'season_id' => $this->season->id,
            'season_pass_type_id' => $passType->id,
            'passholder_email' => 'test@example.com',
            'pass_type' => 'Adult',
            'passholder_first_name' => 'John',
            'passholder_last_name' => 'Doe',
            'passholder_birth_date' => '1990-01-01',
        ]);

        $passRequestId = $passRequest->id;

        $response = $this->actingAs($this->admin)
            ->delete("/api/admin/pass-requests/{$passRequestId}/admin");

        $response->assertStatus(200)
            ->assertJson(['message' => 'Pass request deleted successfully']);

        $this->assertDatabaseMissing('pass_requests', ['id' => $passRequestId]);
    }

    public function test_admin_delete_pass_request_returns_404_for_nonexistent(): void
    {
        $response = $this->actingAs($this->admin)
            ->delete('/api/admin/pass-requests/NONEXISTENT_ULID_ID/admin');

        $response->assertStatus(404);
    }

    public function test_non_admin_cannot_delete_pass_request(): void
    {
        $passType = SeasonPassType::create([
            'season_id' => $this->season->id,
            'pass_type_name' => 'Adult',
            'sort_order' => 0,
        ]);

        $passRequest = PassRequest::create([
            'user_id' => $this->regularUser->id,
            'season_id' => $this->season->id,
            'season_pass_type_id' => $passType->id,
            'passholder_email' => 'test@example.com',
            'pass_type' => 'Adult',
            'passholder_first_name' => 'John',
            'passholder_last_name' => 'Doe',
            'passholder_birth_date' => '1990-01-01',
        ]);

        $response = $this->actingAs($this->regularUser)
            ->delete("/api/admin/pass-requests/{$passRequest->id}/admin");

        $response->assertForbidden();
        $this->assertDatabaseHas('pass_requests', ['id' => $passRequest->id]);
    }

    // ============================================================
    // Admin Pass Request Listing Tests
    // ============================================================

    public function test_admin_can_list_pass_requests_for_season(): void
    {
        $response = $this->actingAs($this->admin)
            ->get("/api/admin/seasons/{$this->season->id}/pass-requests/list");

        $response->assertStatus(200)
            ->assertJsonStructure(['season', 'pass_requests']);
    }

    public function test_admin_pass_request_list_filters_by_season(): void
    {
        $otherSeason = Season::factory()->create();
        $passType = SeasonPassType::create([
            'season_id' => $this->season->id,
            'pass_type_name' => 'Adult',
            'sort_order' => 0,
        ]);

        PassRequest::create([
            'user_id' => $this->regularUser->id,
            'season_id' => $this->season->id,
            'season_pass_type_id' => $passType->id,
            'passholder_email' => 'test@example.com',
            'pass_type' => 'Adult',
            'passholder_first_name' => 'John',
            'passholder_last_name' => 'Doe',
            'passholder_birth_date' => '1990-01-01',
        ]);

        $response = $this->actingAs($this->admin)
            ->get("/api/admin/seasons/{$otherSeason->id}/pass-requests/list");

        $response->assertStatus(200);
        $data = $response->json();
        $this->assertEmpty($data['pass_requests']);
    }

    // ============================================================
    // Admin Invite Codes Tests
    // ============================================================

    public function test_admin_can_list_invite_codes(): void
    {
        InviteCode::create([
            'invite_code' => 'LIST_TEST',
            'max_number_of_uses' => 5,
            'season_id' => $this->season->id,
        ]);

        $response = $this->actingAs($this->admin)->get('/api/admin/invites/list');

        $response->assertStatus(200)
            ->assertJsonIsArray();
        $data = $response->json();
        $this->assertNotEmpty($data);
    }

    public function test_admin_can_create_invite_code(): void
    {
        $response = $this->actingAs($this->admin)->post('/api/admin/invites', [
            'season_id' => $this->season->id,
            'invite_code' => 'NEW_CODE_123',
            'max_number_of_uses' => 10,
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('invite_codes', ['invite_code' => 'NEW_CODE_123']);
    }

    public function test_admin_can_update_invite_code(): void
    {
        $inviteCode = InviteCode::create([
            'invite_code' => 'UPDATE_ME',
            'max_number_of_uses' => 5,
            'season_id' => $this->season->id,
        ]);

        $response = $this->actingAs($this->admin)->put("/api/admin/invites/{$inviteCode->id}", [
            'max_number_of_uses' => 20,
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('invite_codes', [
            'id' => $inviteCode->id,
            'max_number_of_uses' => 20,
        ]);
    }

    public function test_admin_can_archive_invite_code(): void
    {
        $inviteCode = InviteCode::create([
            'invite_code' => 'ARCHIVE_ME',
            'max_number_of_uses' => 5,
            'season_id' => $this->season->id,
        ]);

        $response = $this->actingAs($this->admin)->delete("/api/admin/invites/{$inviteCode->id}");

        $response->assertStatus(200);
        $this->assertSoftDeleted('invite_codes', ['id' => $inviteCode->id]);
    }

    public function test_admin_can_restore_archived_invite_code(): void
    {
        $inviteCode = InviteCode::create([
            'invite_code' => 'RESTORE_ME',
            'max_number_of_uses' => 5,
            'season_id' => $this->season->id,
        ]);
        $inviteCode->delete();

        $response = $this->actingAs($this->admin)->post("/api/admin/invites/{$inviteCode->id}/restore");

        $response->assertStatus(200);
        $this->assertDatabaseHas('invite_codes', [
            'id' => $inviteCode->id,
            'deleted_at' => null,
        ]);
    }

    public function test_admin_invite_list_excludes_archived_by_default(): void
    {
        InviteCode::create([
            'invite_code' => 'ACTIVE_CODE',
            'max_number_of_uses' => 5,
            'season_id' => $this->season->id,
        ]);
        $archived = InviteCode::create([
            'invite_code' => 'ARCHIVED_CODE',
            'max_number_of_uses' => 5,
            'season_id' => $this->season->id,
        ]);
        $archived->delete();

        $response = $this->actingAs($this->admin)->get('/api/admin/invites/list');

        $response->assertStatus(200);
        $data = $response->json();
        $codes = array_column($data, 'invite_code');
        $this->assertContains('ACTIVE_CODE', $codes);
        $this->assertNotContains('ARCHIVED_CODE', $codes);
    }

    public function test_admin_invite_list_includes_archived_when_requested(): void
    {
        $archived = InviteCode::create([
            'invite_code' => 'ARCHIVED_CODE_2',
            'max_number_of_uses' => 5,
            'season_id' => $this->season->id,
        ]);
        $archived->delete();

        $response = $this->actingAs($this->admin)->get('/api/admin/invites/list?include_archived=1');

        $response->assertStatus(200);
        $data = $response->json();
        $codes = array_column($data, 'invite_code');
        $this->assertContains('ARCHIVED_CODE_2', $codes);
    }

    // ============================================================
    // Admin Season Tests
    // ============================================================

    public function test_admin_can_archive_season(): void
    {
        $response = $this->actingAs($this->admin)->delete("/api/admin/seasons/{$this->season->id}");

        $response->assertStatus(200);
        $this->assertSoftDeleted('seasons', ['id' => $this->season->id]);
    }

    public function test_admin_can_restore_archived_season(): void
    {
        $this->season->delete();

        $response = $this->actingAs($this->admin)->post("/api/admin/seasons/{$this->season->id}/restore");

        $response->assertStatus(200);
        $this->assertDatabaseHas('seasons', [
            'id' => $this->season->id,
            'deleted_at' => null,
        ]);
    }

    // ============================================================
    // Admin Pass Type Tests
    // ============================================================

    public function test_admin_can_create_pass_type(): void
    {
        $response = $this->actingAs($this->admin)->post("/api/admin/seasons/{$this->season->id}/pass-types", [
            'pass_type_name' => 'Senior',
            'regular_early_price' => 299.99,
            'regular_regular_price' => 349.99,
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('season_pass_types', [
            'season_id' => $this->season->id,
            'pass_type_name' => 'Senior',
        ]);
    }

    public function test_admin_can_update_pass_type(): void
    {
        $passType = SeasonPassType::create([
            'season_id' => $this->season->id,
            'pass_type_name' => 'Adult',
            'sort_order' => 0,
        ]);

        $response = $this->actingAs($this->admin)->put("/api/admin/pass-types/{$passType->id}", [
            'pass_type_name' => 'Adult Updated',
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('season_pass_types', [
            'id' => $passType->id,
            'pass_type_name' => 'Adult Updated',
        ]);
    }

    public function test_admin_can_delete_pass_type_without_requests(): void
    {
        $passType = SeasonPassType::create([
            'season_id' => $this->season->id,
            'pass_type_name' => 'To Delete',
            'sort_order' => 0,
        ]);

        $response = $this->actingAs($this->admin)->delete("/api/admin/pass-types/{$passType->id}");

        $response->assertStatus(200);
        $this->assertDatabaseMissing('season_pass_types', ['id' => $passType->id]);
    }

    public function test_admin_cannot_delete_pass_type_with_requests(): void
    {
        $passType = SeasonPassType::create([
            'season_id' => $this->season->id,
            'pass_type_name' => 'Has Requests',
            'sort_order' => 0,
        ]);

        PassRequest::create([
            'user_id' => $this->regularUser->id,
            'season_id' => $this->season->id,
            'season_pass_type_id' => $passType->id,
            'passholder_email' => 'test@example.com',
            'pass_type' => 'Has Requests',
            'passholder_first_name' => 'John',
            'passholder_last_name' => 'Doe',
            'passholder_birth_date' => '1990-01-01',
        ]);

        $response = $this->actingAs($this->admin)->delete("/api/admin/pass-types/{$passType->id}");

        $response->assertStatus(400);
        $this->assertDatabaseHas('season_pass_types', ['id' => $passType->id]);
    }

    // ============================================================
    // Admin Email Log Tests
    // ============================================================

    public function test_admin_can_list_email_logs(): void
    {
        EmailLog::create([
            'event' => 'test',
            'email_to' => 'test@example.com',
            'email_from' => 'noreply@example.com',
            'subject' => 'Test Email',
            'body' => 'Test body',
        ]);

        $response = $this->actingAs($this->admin)->get('/api/admin/email-log/list');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'emailLogs',
                'total',
                'page',
                'limit',
            ]);
    }

    public function test_admin_email_log_pagination(): void
    {
        for ($i = 0; $i < 5; $i++) {
            EmailLog::create([
                'event' => 'test',
                'email_to' => "user{$i}@example.com",
                'email_from' => 'noreply@example.com',
                'subject' => 'Test Email',
                'body' => 'Test body',
            ]);
        }

        $response = $this->actingAs($this->admin)->get('/api/admin/email-log/list?limit=3&page=1');

        $response->assertStatus(200);
        $data = $response->json();
        $this->assertCount(3, $data['emailLogs']);
        $this->assertEquals(5, $data['total']);
    }

    public function test_admin_email_log_filter_by_recipient(): void
    {
        EmailLog::create([
            'event' => 'test',
            'email_to' => 'findme@example.com',
            'email_from' => 'noreply@example.com',
            'subject' => 'Test',
            'body' => 'Body',
        ]);
        EmailLog::create([
            'event' => 'test',
            'email_to' => 'other@example.com',
            'email_from' => 'noreply@example.com',
            'subject' => 'Test',
            'body' => 'Body',
        ]);

        $response = $this->actingAs($this->admin)->get('/api/admin/email-log/list?to=findme');

        $response->assertStatus(200);
        $data = $response->json();
        $this->assertEquals(1, $data['total']);
        $this->assertEquals('findme@example.com', $data['emailLogs'][0]['email_to']);
    }

    public function test_non_admin_cannot_access_email_logs(): void
    {
        $response = $this->actingAs($this->regularUser)->get('/api/admin/email-log/list');
        $response->assertForbidden();
    }

    // ============================================================
    // Admin Assign/Clear Pass Codes Tests
    // ============================================================

    public function test_admin_can_assign_promo_codes(): void
    {
        $passType = SeasonPassType::create([
            'season_id' => $this->season->id,
            'pass_type_name' => 'Adult',
            'sort_order' => 0,
        ]);

        $passRequest = PassRequest::create([
            'user_id' => $this->regularUser->id,
            'season_id' => $this->season->id,
            'season_pass_type_id' => $passType->id,
            'passholder_email' => 'test@example.com',
            'pass_type' => 'Adult',
            'passholder_first_name' => 'John',
            'passholder_last_name' => 'Doe',
            'passholder_birth_date' => '1990-01-01',
        ]);

        $response = $this->actingAs($this->admin)
            ->post("/api/admin/seasons/{$this->season->id}/pass-requests/assign-codes", [
                'pass_request_ids' => [$passRequest->id],
                'codes' => 'PROMO123',
            ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('pass_requests', [
            'id' => $passRequest->id,
            'promo_code' => 'PROMO123',
        ]);
    }

    public function test_admin_can_clear_promo_codes(): void
    {
        $passType = SeasonPassType::create([
            'season_id' => $this->season->id,
            'pass_type_name' => 'Adult',
            'sort_order' => 0,
        ]);

        $passRequest = PassRequest::create([
            'user_id' => $this->regularUser->id,
            'season_id' => $this->season->id,
            'season_pass_type_id' => $passType->id,
            'passholder_email' => 'test@example.com',
            'pass_type' => 'Adult',
            'passholder_first_name' => 'John',
            'passholder_last_name' => 'Doe',
            'passholder_birth_date' => '1990-01-01',
            'promo_code' => 'EXISTING_CODE',
            'assign_code_date' => now(),
        ]);

        $response = $this->actingAs($this->admin)
            ->post("/api/admin/seasons/{$this->season->id}/pass-requests/clear-codes", [
                'pass_request_ids' => [$passRequest->id],
            ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('pass_requests', [
            'id' => $passRequest->id,
            'promo_code' => null,
        ]);
    }

    public function test_assign_codes_fails_when_not_enough_codes(): void
    {
        $passType = SeasonPassType::create([
            'season_id' => $this->season->id,
            'pass_type_name' => 'Adult',
            'sort_order' => 0,
        ]);

        $passRequest1 = PassRequest::create([
            'user_id' => $this->regularUser->id,
            'season_id' => $this->season->id,
            'season_pass_type_id' => $passType->id,
            'passholder_email' => 'test1@example.com',
            'pass_type' => 'Adult',
            'passholder_first_name' => 'John',
            'passholder_last_name' => 'Doe',
            'passholder_birth_date' => '1990-01-01',
        ]);
        $passRequest2 = PassRequest::create([
            'user_id' => $this->admin->id,
            'season_id' => $this->season->id,
            'season_pass_type_id' => $passType->id,
            'passholder_email' => 'test2@example.com',
            'pass_type' => 'Adult',
            'passholder_first_name' => 'Jane',
            'passholder_last_name' => 'Doe',
            'passholder_birth_date' => '1990-01-01',
        ]);

        // Only 1 code provided for 2 requests
        $response = $this->actingAs($this->admin)
            ->post("/api/admin/seasons/{$this->season->id}/pass-requests/assign-codes", [
                'pass_request_ids' => [$passRequest1->id, $passRequest2->id],
                'codes' => 'ONLY_ONE_CODE',
            ]);

        $response->assertStatus(422);
    }

    public function test_admin_can_import_single_column_promo_codes_using_current_date(): void
    {
        $today = now()->toDateString();
        $response = $this->actingAs($this->admin)
            ->post("/api/admin/seasons/{$this->season->id}/promo-codes/import", [
                'country' => 'USA',
                'tsv' => "CODEONLY1\nCODEONLY2",
            ]);

        $response->assertStatus(200)
            ->assertJson(['imported' => 2]);

        $this->assertDatabaseHas('promo_code_repository', [
            'promo_code' => 'CODEONLY1',
            'season_id' => $this->season->id,
            'country' => 'USA',
        ]);
        $this->assertDatabaseHas('promo_code_repository', [
            'promo_code' => 'CODEONLY2',
            'season_id' => $this->season->id,
            'country' => 'USA',
        ]);

        $codeOnly1 = PromoCodeRepository::find('CODEONLY1');
        $codeOnly2 = PromoCodeRepository::find('CODEONLY2');
        $this->assertEquals($today, $codeOnly1?->start_date?->toDateString());
        $this->assertEquals($today, $codeOnly2?->start_date?->toDateString());
    }

    public function test_admin_import_promo_codes_reports_invalid_date_and_imports_valid_rows(): void
    {
        $response = $this->actingAs($this->admin)
            ->post("/api/admin/seasons/{$this->season->id}/promo-codes/import", [
                'country' => 'Canada',
                'tsv' => "VALID1\t2026-01-15\nINVALID1\tNOT-A-DATE\nVALID2\t2026-01-16",
            ]);

        $response->assertStatus(200)
            ->assertJson(['imported' => 2]);

        $errors = $response->json('errors');
        $this->assertIsArray($errors);
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('invalid date', strtolower($errors[0]));

        $this->assertDatabaseHas('promo_code_repository', [
            'promo_code' => 'VALID1',
            'country' => 'Canada',
        ]);
        $this->assertDatabaseHas('promo_code_repository', [
            'promo_code' => 'VALID2',
            'country' => 'Canada',
        ]);
        $valid1 = PromoCodeRepository::find('VALID1');
        $valid2 = PromoCodeRepository::find('VALID2');
        $this->assertEquals('2026-01-15', $valid1?->start_date?->toDateString());
        $this->assertEquals('2026-01-16', $valid2?->start_date?->toDateString());
        $this->assertDatabaseMissing('promo_code_repository', [
            'promo_code' => 'INVALID1',
        ]);
    }

    public function test_auto_assign_usa_filter_includes_null_country_requests(): void
    {
        $passType = SeasonPassType::create([
            'season_id' => $this->season->id,
            'pass_type_name' => 'Adult',
            'sort_order' => 0,
        ]);

        PromoCodeRepository::create([
            'promo_code' => 'USA_CODE_1',
            'season_id' => $this->season->id,
            'start_date' => now()->toDateString(),
            'expiration_date' => now()->addYear()->toDateString(),
            'country' => 'USA',
            'is_suspended' => false,
        ]);

        $passRequest = PassRequest::create([
            'user_id' => $this->regularUser->id,
            'season_id' => $this->season->id,
            'season_pass_type_id' => $passType->id,
            'passholder_email' => 'nullcountry@example.com',
            'pass_type' => 'Adult',
            'passholder_first_name' => 'Null',
            'passholder_last_name' => 'Country',
            'passholder_birth_date' => '1990-01-01',
            'country' => null,
        ]);

        $response = $this->actingAs($this->admin)
            ->post("/api/admin/seasons/{$this->season->id}/promo-codes/auto-assign", []);

        $response->assertStatus(200)
            ->assertJson(['assigned' => 1]);

        $this->assertDatabaseHas('pass_requests', [
            'id' => $passRequest->id,
            'promo_code' => 'USA_CODE_1',
            'country' => null,
        ]);
    }

    public function test_auto_assign_canada_filter_excludes_null_country_requests(): void
    {
        $passType = SeasonPassType::create([
            'season_id' => $this->season->id,
            'pass_type_name' => 'Adult',
            'sort_order' => 0,
        ]);

        PromoCodeRepository::create([
            'promo_code' => 'CAN_CODE_1',
            'season_id' => $this->season->id,
            'start_date' => now()->toDateString(),
            'expiration_date' => now()->addYear()->toDateString(),
            'country' => 'Canada',
            'is_suspended' => false,
        ]);

        $nullCountryRequest = PassRequest::create([
            'user_id' => $this->regularUser->id,
            'season_id' => $this->season->id,
            'season_pass_type_id' => $passType->id,
            'passholder_email' => 'nullcountry2@example.com',
            'pass_type' => 'Adult',
            'passholder_first_name' => 'Null',
            'passholder_last_name' => 'Country2',
            'passholder_birth_date' => '1990-01-01',
            'country' => null,
        ]);

        $canadaRequest = PassRequest::create([
            'user_id' => $this->regularUser->id,
            'season_id' => $this->season->id,
            'season_pass_type_id' => $passType->id,
            'passholder_email' => 'canada@example.com',
            'pass_type' => 'Adult',
            'passholder_first_name' => 'Canada',
            'passholder_last_name' => 'User',
            'passholder_birth_date' => '1990-01-01',
            'country' => 'Canada',
        ]);

        $response = $this->actingAs($this->admin)
            ->post("/api/admin/seasons/{$this->season->id}/promo-codes/auto-assign", []);

        $response->assertStatus(200)
            ->assertJson(['assigned' => 1]);

        $this->assertDatabaseHas('pass_requests', [
            'id' => $canadaRequest->id,
            'promo_code' => 'CAN_CODE_1',
        ]);
        $this->assertDatabaseHas('pass_requests', [
            'id' => $nullCountryRequest->id,
            'promo_code' => null,
            'country' => null,
        ]);
    }

    public function test_auto_assign_without_country_processes_both_usa_and_canada(): void
    {
        $passType = SeasonPassType::create([
            'season_id' => $this->season->id,
            'pass_type_name' => 'Adult',
            'sort_order' => 0,
        ]);

        PromoCodeRepository::create([
            'promo_code' => 'USA_DEFAULT_1',
            'season_id' => $this->season->id,
            'start_date' => now()->toDateString(),
            'expiration_date' => now()->addYear()->toDateString(),
            'country' => 'USA',
            'is_suspended' => false,
        ]);
        PromoCodeRepository::create([
            'promo_code' => 'CAN_DEFAULT_1',
            'season_id' => $this->season->id,
            'start_date' => now()->toDateString(),
            'expiration_date' => now()->addYear()->toDateString(),
            'country' => 'Canada',
            'is_suspended' => false,
        ]);

        $usaRequest = PassRequest::create([
            'user_id' => $this->regularUser->id,
            'season_id' => $this->season->id,
            'season_pass_type_id' => $passType->id,
            'passholder_email' => 'usa-default@example.com',
            'pass_type' => 'Adult',
            'passholder_first_name' => 'Usa',
            'passholder_last_name' => 'Default',
            'passholder_birth_date' => '1990-01-01',
            'country' => 'USA',
        ]);

        $canadaRequest = PassRequest::create([
            'user_id' => $this->regularUser->id,
            'season_id' => $this->season->id,
            'season_pass_type_id' => $passType->id,
            'passholder_email' => 'canada-default@example.com',
            'pass_type' => 'Adult',
            'passholder_first_name' => 'Canada',
            'passholder_last_name' => 'Default',
            'passholder_birth_date' => '1990-01-01',
            'country' => 'Canada',
        ]);

        $response = $this->actingAs($this->admin)
            ->post("/api/admin/seasons/{$this->season->id}/promo-codes/auto-assign", []);

        $response->assertStatus(200)
            ->assertJson(['assigned' => 2]);

        $this->assertDatabaseHas('pass_requests', [
            'id' => $usaRequest->id,
            'promo_code' => 'USA_DEFAULT_1',
        ]);
        $this->assertDatabaseHas('pass_requests', [
            'id' => $canadaRequest->id,
            'promo_code' => 'CAN_DEFAULT_1',
        ]);
    }

    public function test_auto_assign_without_country_assigns_canada_codes_when_only_canada_available(): void
    {
        $passType = SeasonPassType::create([
            'season_id' => $this->season->id,
            'pass_type_name' => 'Adult',
            'sort_order' => 0,
        ]);

        // Only Canada codes exist — no USA codes
        PromoCodeRepository::create([
            'promo_code' => 'CAN_ONLY_1',
            'season_id' => $this->season->id,
            'start_date' => now()->toDateString(),
            'expiration_date' => now()->addYear()->toDateString(),
            'country' => 'Canada',
            'is_suspended' => false,
        ]);

        $canadaRequest = PassRequest::create([
            'user_id' => $this->regularUser->id,
            'season_id' => $this->season->id,
            'season_pass_type_id' => $passType->id,
            'passholder_email' => 'canada-only@example.com',
            'pass_type' => 'Adult',
            'passholder_first_name' => 'Canada',
            'passholder_last_name' => 'Only',
            'passholder_birth_date' => '1990-01-01',
            'country' => 'Canada',
        ]);

        $response = $this->actingAs($this->admin)
            ->post("/api/admin/seasons/{$this->season->id}/promo-codes/auto-assign", []);

        $response->assertStatus(200)
            ->assertJson(['assigned' => 1]);

        $this->assertDatabaseHas('pass_requests', [
            'id' => $canadaRequest->id,
            'promo_code' => 'CAN_ONLY_1',
        ]);
    }
}
