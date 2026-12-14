<?php

namespace Tests\Feature;

use BWH\Auth\Models\AuthAuditLog;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * auth-laravel 0.33.2 records who was really acting during a provider-issued "view as" in
 * `auth_audit_log.acting_subject`. The column comes from a host migration copied from the
 * package; this checks it upgrades an existing log without touching its rows.
 */
class AuditActingSubjectMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_upgrade_adds_acting_subject_to_an_existing_audit_log_and_keeps_its_rows(): void
    {
        $this->assertTrue(Schema::hasColumn('auth_audit_log', 'acting_subject'));

        // Model the log as it was before the upgrade, with a row already in it.
        Schema::table('auth_audit_log', function (Blueprint $table): void {
            $table->dropIndex(['acting_subject', 'created_at']);
            $table->dropColumn('acting_subject');
        });
        $existing = AuthAuditLog::create(['event' => AuthAuditLog::EVENT_LOGGED_OUT, 'succeeded' => true]);

        $migration = require database_path('migrations/2026_12_10_000000_add_acting_subject_to_auth_audit_log.php');
        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasColumn('auth_audit_log', 'acting_subject'));
        $this->assertNull($existing->fresh()->acting_subject);

        $acting = AuthAuditLog::create([
            'event' => AuthAuditLog::EVENT_LOGGED_OUT, 'succeeded' => true, 'acting_subject' => 'provider-subject-1',
        ]);
        $this->assertSame('provider-subject-1', $acting->fresh()->acting_subject);

        $migration->down();
        $this->assertFalse(Schema::hasColumn('auth_audit_log', 'acting_subject'));
        $this->assertSame(2, AuthAuditLog::count());
    }
}
