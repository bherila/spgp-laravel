<?php

namespace App\Models;

use App\Traits\SerializesDatesAsLocal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A season someone has through one of the identity provider's invite codes
 * (App\Services\SeasonCodes\SeasonCodeRedemptions).
 *
 * @property int $id
 * @property int $user_id
 * @property int $season_id
 * @property int $provider_code_id
 * @property int|null $provider_redemption_id
 * @property Carbon $redeemed_at
 */
class SeasonCodeRedemption extends Model
{
    use SerializesDatesAsLocal;

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'season_id',
        'provider_code_id',
        'provider_redemption_id',
        'redeemed_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'season_id' => 'integer',
            'provider_code_id' => 'integer',
            'provider_redemption_id' => 'integer',
            'redeemed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Season, $this> */
    public function season(): BelongsTo
    {
        return $this->belongsTo(Season::class);
    }
}
