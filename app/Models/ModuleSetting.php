<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row per (vessel_name, module) pair -- the mobile module's on/off state
 * for that vessel. A vessel with no row for a module is enabled by default;
 * this model never expresses "off" by absence, only by an explicit
 * is_enabled=false row. See App\Http\Controllers\API\ModuleSettingController
 * for how the default is applied.
 */
class ModuleSetting extends Model
{
    protected $table = 'module_settings';

    /** The only module names the mobile app and portal understand. */
    public const MODULES = ['viq', 'vessel_photos', 'drill'];

    protected $fillable = [
        'vessel_name',
        'module',
        'is_enabled',
        'updated_by',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
    ];
}
