<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A citizen's approval (MA_) or objection (MX_) of a civic move request; their
 * latest record. Written only by the chain tracker.
 *
 * @property int $id
 * @property int $request_id
 * @property int $voter_user_id
 * @property string $voter_address
 * @property bool $approve
 * @property string $txid
 * @property int $height
 */
class CivicMoveVote extends Model
{
    protected $table = 'civic_move_votes';

    protected $guarded = ['*'];

    protected $casts = [
        'approve' => 'boolean',
        'request_id' => 'integer',
        'voter_user_id' => 'integer',
        'height' => 'integer',
    ];
}
