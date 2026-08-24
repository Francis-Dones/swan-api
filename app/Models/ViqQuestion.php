<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One VIQ question. The bank is reference data seeded from
 * database/data/viq_questions.json and mirrored by the Flutter app's local
 * copy, so nothing in the API writes to this table at runtime.
 */
class ViqQuestion extends Model
{
    protected $table = 'viq_questions';

    protected $fillable = [
        'question_id',
        'category',
        'text',
        'section',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];
}
