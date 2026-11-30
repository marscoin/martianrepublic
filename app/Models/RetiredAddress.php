<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An address whose key must be treated as known to someone else. The chain
 * tracker (scripts/track_blockchain.py) credits no record signed by it.
 */
class RetiredAddress extends Model
{
    protected $table = 'retired_addresses';

    protected $guarded = ['id'];

    protected $casts = [
        'retired_at' => 'datetime',
    ];

    /**
     * Whether the address may no longer act for anyone: listed here, or the
     * old address of a confirmed civic move or migration. The same rule as
     * is_retired_address() in the tracker.
     */
    public static function isRetired(string $address): bool
    {
        return self::where('address', $address)->exists() || CivicMove::addressMovedAway($address);
    }
}
