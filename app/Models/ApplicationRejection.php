<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A citizen sent back an open application: the part named by `field` was
 * cleared for the applicant to upload again. See App\Services\ApplicationRejections.
 *
 * @property int $id
 * @property int $applicant_user_id
 * @property string $field
 * @property string $reason
 * @property int $reporter_user_id
 * @property Carbon|null $created_at
 */
class ApplicationRejection extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'application_rejections';

    protected $guarded = ['id'];

    protected $casts = [
        'applicant_user_id' => 'integer',
        'reporter_user_id' => 'integer',
        'created_at' => 'datetime',
    ];
}
