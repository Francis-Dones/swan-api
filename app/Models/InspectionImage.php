<?php
// app/Models/InspectionImage.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class InspectionImage extends Model
{
    use HasFactory;

    protected $table = 'inspection_images';

    /**
     * Every column except image_data.
     *
     * List endpoints select this explicitly so a vessel/inspection listing
     * never drags a set of multi-megabyte base64 blobs out of Postgres and
     * down the wire. The blob is served by GET /api/inspection-images/{id}.
     * A new column has to be added here to appear in list responses.
     */
    public const LIST_COLUMNS = [
        'id',
        'vessel_id',
        'inspection_id',
        'vessel_name',
        'image_name',
        'image_mime_type',
        'image_size',
        'inspection_type',
        'inspection_location',
        'inspector_name',
        'remarks',
        'detection_status',
        'detection_confidence',
        'is_active',
        'inspection_date',
        'created_at',
        'updated_at',
    ];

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
