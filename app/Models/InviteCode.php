<?php

namespace App\Models;

use App\Traits\SerializesDatesAsLocal;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A season invite code from before season codes moved to the identity provider
 * (docs/season-codes.md). None admits anyone now; the people who redeemed one
 * (invite_code_user) keep its season, archived or not.
 */
class InviteCode extends Model
{
    use HasFactory, SerializesDatesAsLocal, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'season_id',
        'invite_code',
        'max_number_of_uses',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'season_id' => 'integer',
            'max_number_of_uses' => 'integer',
        ];
    }

    /**
     * Get the season that this invite code belongs to.
     */
    public function season(): BelongsTo
    {
        return $this->belongsTo(Season::class);
    }

    /**
     * Get the users that used this invite code.
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }
}
