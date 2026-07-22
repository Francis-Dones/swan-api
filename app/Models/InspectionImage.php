<?php
// app/Models/InspectionImage.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class InspectionImage extends Model
{
    use HasFactory;

    protected $table = 'inspection_images';

protected $fillable = [
    'vessel_id',
    'inspection_id',
    'vessel_name',
    'image_name',
    'image_data',
    'image_mime_type',
    'image_size',
    'inspection_type',
    'inspection_location',
    'inspector_name',
    'remarks',
    'inspection_date',
    'detection_status',
    'detection_confidence',
    'is_active'  // Add this
];

    protected $casts = [
        'inspection_date' => 'datetime',
        'is_active' => 'boolean',
        'image_size' => 'integer'
    ];
}
