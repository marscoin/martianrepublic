<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

/**
 * A request, published on chain (MV_), to move an account's civic identity to
 * a new address; citizens approve (MA_) or object (MX_). Written only by the
 * chain tracker (scripts/track_blockchain.py); the website only reads it.
 * See MarsWallet docs/CIVIC_MOVE_SPEC.md.
 *
 * @property int $id
 * @property string $txid
 * @property string $cid
 * @property int $user_id
 * @property string $old_address
 * @property string $new_address
 * @property string|null $note
 * @property int $opened_height
 * @property Carbon|null $opened_at
 * @property string $status
 * @property int|null $applied_height
 * @property Carbon|null $applied_at
 */
class CivicMoveRequest extends Model
{
    public const PENDING = 'pending';

    public const CONTESTED = 'contested';

    public const APPLIED = 'applied';

    public const REJECTED = 'rejected';

    public const EXPIRED = 'expired';

    public const OPEN = [self::PENDING, self::CONTESTED];

    /** W, the challenge window, in blocks (about one sol). */
    public const WINDOW_BLOCKS = 720;

    /** Unapplied requests expire after 30 sols. */
    public const EXPIRY_BLOCKS = 30 * 720;

    /** Marscoin's target block interval, for estimating times. */
    public const BLOCK_SECONDS = 123;

    protected $table = 'civic_move_requests';

    protected $guarded = ['*'];

    protected $casts = [
        'opened_at' => 'datetime',
        'applied_at' => 'datetime',
        'opened_height' => 'integer',
        'applied_height' => 'integer',
        'user_id' => 'integer',
    ];

    public function votes(): HasMany
    {
        return $this->hasMany(CivicMoveVote::class, 'request_id');
    }

    /**
     * True when the address is the new address of a request still open.
     * Such an address must not become a fresh account on sign-in, or the
     * move could no longer apply (the new address would belong to another
     * account).
     */
    public static function awaitedAddress(string $address): bool
    {
        try {
            return self::where('new_address', $address)->whereIn('status', self::OPEN)->exists();
        } catch (QueryException $error) {
            // Before the table is migrated: sign-in must keep working.
            report($error);

            return false;
        }
    }
}
