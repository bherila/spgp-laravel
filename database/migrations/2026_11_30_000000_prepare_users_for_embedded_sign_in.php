<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What embedded sign-in needs on the users table (docs/embedded-auth.md):
 *
 * - the provider binding (oauth_provider, oauth_subject), which the package's sign-in
 *   resolves accounts by. API identity links moved to their own table in #84/#85 so these
 *   names mean only this;
 * - registration_id, the durable id a new account is registered at the provider under
 *   (its application-owned registration takes it as `external_id`);
 * - name, generated from first and last name, which the one-time account import reads.
 *
 * Plus the import's ownership ledger, one row per account moved to the provider.
 */
return new class extends Migration
{
    public function up(): void
    {
        $name = DB::connection()->getDriverName() === 'sqlite'
            ? "trim(coalesce(first_name, '') || ' ' || coalesce(last_name, ''))"
            : "trim(concat(coalesce(first_name, ''), ' ', coalesce(last_name, '')))";

        Schema::table('users', function (Blueprint $table) use ($name) {
            $table->string('oauth_provider', 64)->nullable();
            $table->string('oauth_subject')->nullable();
            $table->uuid('registration_id')->nullable()->unique();
            $table->string('name', 511)->virtualAs($name);
            $table->unique(['oauth_provider', 'oauth_subject']);
        });

        Schema::create('local_identity_migrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('provider', 64);
            $table->string('subject', 255);
            $table->string('client_id', 255);
            $table->string('target_fingerprint', 64);
            $table->string('source_fingerprint', 64);
            $table->unsignedInteger('passkeys_copied');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // The ledger is the proof of which accounts moved to the provider. It is kept while
        // provider accounts and bindings exist (docs/embedded-auth.md).
        if (DB::table('local_identity_migrations')->exists()) {
            throw new RuntimeException('Accounts have been moved to the provider; keep the ledger and the bindings.');
        }

        Schema::drop('local_identity_migrations');

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['oauth_provider', 'oauth_subject']);
            $table->dropUnique(['registration_id']);
            $table->dropColumn(['name', 'oauth_provider', 'oauth_subject', 'registration_id']);
        });
    }
};
