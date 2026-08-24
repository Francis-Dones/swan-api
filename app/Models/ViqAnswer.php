<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One answer to one VIQ question for one vessel.
 *
 * A vessel's questionnaire is filled in by several persons-in-charge over one
 * "open" cycle. The partial unique index viq_answers_open_unique guarantees at
 * most one row per (vessel_name, question_id) WHERE status = 'open'; uploading
 * flips the cycle's rows to 'uploaded', which frees the index so the next
 * cycle can start while the history stays.
 *
 * status: 'open' (current cycle) | 'uploaded' (submitted under upload_batch_id).
 */
class ViqAnswer extends Model
{
    protected $table = 'viq_answers';

    public const STATUS_OPEN = 'open';

    public const STATUS_UPLOADED = 'uploaded';

    protected $fillable = [
        'vessel_name',
        'question_id',
        'answer',
        'remarks',
        'answered_by_pic',
        'answered_by_user',
        'answered_at',
        'status',
        'upload_batch_id',
    ];

    protected $casts = [
        'answered_at' => 'datetime',
    ];
}
