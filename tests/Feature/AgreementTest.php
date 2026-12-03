<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The confidentiality agreement, for people the provider admitted without registering here. */
class AgreementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
    }

    public function test_someone_who_has_not_accepted_it_is_asked_first(): void
    {
        $user = User::factory()->withoutAgreement()->create();

        $this->actingAs($user)->get('/dashboard')->assertRedirect(route('agreement.show'));
        $this->actingAs($user)->getJson('/api/pass-requests')->assertForbidden()
            ->assertJsonPath('agreement_url', route('agreement.show'));
        $this->actingAs($user)->get('/agreement')->assertOk()->assertSee('keep the details of this program confidential');
    }

    public function test_accepting_it_records_when_and_returns_to_the_page_asked_for(): void
    {
        $user = User::factory()->withoutAgreement()->create();
        $this->actingAs($user)->get('/dashboard');

        $this->actingAs($user)->post('/agreement', [])->assertSessionHasErrors('agreement');
        $this->assertNull($user->fresh()->agreement_accepted_at);

        $this->actingAs($user)->post('/agreement', ['agreement' => '1'])->assertRedirect('/dashboard');
        $this->assertNotNull($user->fresh()->agreement_accepted_at);
        $this->actingAs($user->fresh())->get('/dashboard')->assertOk();
    }

    public function test_people_who_accepted_it_go_straight_through(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/dashboard')->assertOk();
        $this->actingAs($user)->get('/agreement')->assertRedirect('/dashboard');
    }
}
