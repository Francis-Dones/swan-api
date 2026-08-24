<?php
// app/Models/TbExam.php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TbExam extends Model
{
    use HasFactory;

    protected $table = 'tb_exam';

    protected $fillable = [
        'exam_id',
        'vessel_name',
        'person_in_charge',
        'submitted_date',
        'submitted_by',
        'email',
        'answers',
        // Review workflow columns (added by 2026_08_24_100003).
        'upload_batch_id',
        'review_status',
        'reviewed_by',
        'reviewed_at',
        'review_remarks',
    ];

    protected $casts = [
        'answers' => 'array',
        'submitted_date' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    // NOTE: there used to be a getAnswersAttribute/setAnswersAttribute pair
    // here. An accessor/mutator takes precedence over a cast, so the 'answers'
    // => 'array' cast was never actually applied, and the mutator json_encode'd
    // whatever it was handed -- double-encoding any value that was already a
    // JSON string. The cast alone does the right thing in both directions.
}
