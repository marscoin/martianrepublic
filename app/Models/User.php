<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property Profile $profile
 * @property Feed[] $feeds
 * @property HDWallet $hdWallet
 * @property Citizen $citizen
 * @property CivicWallet $civicWallet
 */
class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'fullname',
        'email',
        'password',
        'status',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'session_epoch',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'session_epoch' => 'datetime',
    ];

    // Define the relationship to Profile
    public function profile(): HasOne
    {
        return $this->hasOne(Profile::class, 'userid', 'id');
    }

    // Define the relationship to Feed
    public function feeds(): HasMany
    {
        return $this->hasMany(Feed::class, 'userid', 'id');
    }

    public function hdWallet(): HasOne
    {
        return $this->hasOne(HDWallet::class, 'user_id');
    }

    public function citizen(): HasOne
    {
        return $this->hasOne(Citizen::class, 'userid');
    }

    /**
     * Get the user's civic wallet.
     */
    public function civicWallet(): HasOne
    {
        return $this->hasOne(CivicWallet::class, 'user_id');
    }
}
