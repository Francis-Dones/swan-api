<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DrillSubmission extends Model
{
    protected $table = 'drill_submissions';

    /**
     * Every column except `answers`.
     *
     * GET /drill-submissions (the portal's results table) selects this
     * explicitly so a listing never drags the full per-question answers
     * blob out of Postgres for every row. GET /drill-submissions/{id}
     * returns the full row, answers included.
     */
    public const LIST_COLUMNS = [
        'id',
        'vessel_name',
        'rank',
        'submitted_by',
        'email',
        'score',
        'total',
        'percentage',
        'submitted_date',
        'created_at',
        'updated_at',
    ];

    protected $fillable = [
        'vessel_name',
        'rank',
        'submitted_by',
        'email',
        'score',
        'total',
        'percentage',
        'answers',
        'submitted_date',
    ];

    protected $casts = [
        'answers' => 'array',
        'submitted_date' => 'datetime',
        'score' => 'integer',
        'total' => 'integer',
        'percentage' => 'integer',
    ];
}
