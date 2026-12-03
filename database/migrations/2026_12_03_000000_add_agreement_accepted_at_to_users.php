<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When each person accepted the confidentiality agreement. Registration asked for it but did not
 * record it; people who now arrive by signing in at the provider are asked once, by
 * App\Http\Middleware\EnsureAgreementAccepted. Everyone already here is recorded as having
 * accepted it when their account was created, so nobody already in is asked again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('agreement_accepted_at')->nullable();
        });

        DB::table('users')->whereNull('agreement_accepted_at')
            ->update(['agreement_accepted_at' => DB::raw('COALESCE(created_at, CURRENT_TIMESTAMP)')]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('agreement_accepted_at');
        });
    }
};
