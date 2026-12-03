<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Seasons people have through the identity provider's invite codes: one row per person and
 * provider code, from the code's payload (docs/season-codes.md). Codes from the invite_codes
 * table keep their invite_code_user rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('season_code_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('season_id')->constrained()->cascadeOnDelete();
            // The provider's ids: of the code, and of the redemption once the feed has reported it.
            $table->unsignedBigInteger('provider_code_id');
            $table->unsignedBigInteger('provider_redemption_id')->nullable()->unique('season_code_redemptions_provider_id_unique');
            $table->timestamp('redeemed_at');
            $table->timestamps();

            $table->unique(['user_id', 'provider_code_id'], 'season_code_redemptions_user_code_unique');
            $table->index(['season_id', 'user_id'], 'season_code_redemptions_season_user');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('season_code_redemptions');
    }
};
