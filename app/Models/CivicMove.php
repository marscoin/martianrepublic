<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CivicMove extends Model
{
    public const AWAITING_EMAIL = 'awaiting_email';

    public const CONFIRMED = 'confirmed';

    public const CANCELLED = 'cancelled';

    public const EXPIRED = 'expired';

    public const MANUAL_REVIEW = 'manual_review';

    protected $table = 'civic_moves';

    protected $guarded = ['id'];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'expires_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * True when the address was once a civic identity and has been moved
     * away from, by this flow or by the older web migration. Its key must be
     * treated as known to someone else.
     */
    public static function addressMovedAway(string $address): bool
    {
        return self::where('old_address', $address)->where('status', self::CONFIRMED)->exists()
            || DB::table('civic_wallet_migrations')->where('old_address', $address)->where('status', 'confirmed')->exists();
    }

    /**
     * The current civic address of the account that moved away from this
     * address, or null when no confirmed move or migration left it.
     */
    public static function movedTo(string $address): ?string
    {
        $userId = self::where('old_address', $address)->where('status', self::CONFIRMED)
            ->orderByDesc('confirmed_at')->orderByDesc('id')->value('user_id')
            ?? DB::table('civic_wallet_migrations')->where('old_address', $address)->where('status', 'confirmed')
                ->orderByDesc('confirmed_at')->orderByDesc('id')->value('user_id');
        if ($userId === null) {
            return null;
        }
        $current = CivicWallet::where('user_id', $userId)->value('public_addr');

        return is_string($current) && $current !== '' && $current !== $address ? $current : null;
    }

    /**
     * Whether the account has a civic history that must not be wiped or
     * replaced from the website: on-chain civic activity, or any recorded
     * civic wallet migration or move request.
     */
    public static function accountHasCivicHistory(int $userId): bool
    {
        return Feed::where('userid', $userId)->whereIn('tag', ['GP', 'CT', 'ED'])->exists()
            || DB::table('civic_wallet_migrations')->where('user_id', $userId)->exists()
            || self::where('user_id', $userId)->exists();
    }

    /**
     * Marks an unanswered request expired once its link has run out.
     */
    public function expireIfDue(): void
    {
        if ($this->status === self::AWAITING_EMAIL && $this->expires_at && $this->expires_at->isPast()) {
            self::where('id', $this->id)->where('status', self::AWAITING_EMAIL)->update(['status' => self::EXPIRED, 'updated_at' => now()]);
            $this->refresh();
        }
    }
}
