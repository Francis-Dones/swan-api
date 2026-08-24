<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DrillQuestion extends Model
{
    protected $table = 'drill_questions';

    protected $fillable = [
        'question_no',
        'question',
        'category',
        'person_in_charge',
        'sms_reference',
        'option_a',
        'option_b',
        'option_c',
        'option_d',
        'correct_answer',
        'remarks',
        'difficulty',
        'is_active',
    ];
}
