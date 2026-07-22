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
        'answers'
    ];

    protected $casts = [
        'answers' => 'array',
        'submitted_date' => 'datetime'
    ];

    // Accessor to get answers as array
    public function getAnswersAttribute($value)
    {
        return json_decode($value, true);
    }

    // Mutator to ensure answers are stored as JSON
    public function setAnswersAttribute($value)
    {
        $this->attributes['answers'] = json_encode($value);
    }
}