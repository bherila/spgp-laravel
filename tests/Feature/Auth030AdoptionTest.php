<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Auth030AdoptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_old_password_hash_session_is_refused(): void
    {
        $user = User::factory()->admin()->create();
        $oldHash = $user->password;
        $user->forceFill(['password' => Hash::make('replacement-password')])->save();

        $this->actingAs($user)->withSession(['password_hash_web' => $oldHash])
            ->getJson('/api/admin/invites/list')->assertUnauthorized();
        $this->assertGuest();
    }

    private function databaseSessions(): void
    {
        config(['session.driver' => 'database', 'session.lottery' => [0, 100]]);
    }

    private function device(string $id, int $userId): void
    {
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $userId, 'payload' => base64_encode(serialize([])), 'last_activity' => now()->timestamp,
        ]);
    }
}
