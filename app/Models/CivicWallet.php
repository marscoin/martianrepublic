<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CivicWallet extends Model
{
    use HasFactory;

    /**
     * The database table used by the model.
     *
     */
    protected $table = 'civic_wallet';

    protected $fillable = [
        'user_id', 'wallet_type', 'backup', 'encrypted_seed', 'public_addr',
    ];

    /**
     * The attributes excluded from the model's JSON form.
     *
     */
    public static $rules = [
        'password' => 'required|between:6,32',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected $casts = [
        'opened_at' => 'datetime',
        'created_at' => 'datetime',
    ];
}
