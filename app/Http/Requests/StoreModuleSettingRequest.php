<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RequiresDeveloper;
use App\Models\ModuleSetting;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/module-settings -- developer toggles one module on or off for
 * one vessel. Developer-only (RequiresDeveloper): a shore ('admin') or crew
 * token is refused with a 403 -- module control is not a general shore
 * feature.
 *
 * Body: {"vessel_name": "...", "module": "viq"|"vessel_photos"|"drill", "is_enabled": true}
 *
 * updated_by is NOT accepted from the body -- it was client-spoofable. It is
 * derived server-side from the authenticated developer account (see
 * updatedBy()), same reasoning as ReviewExamRequest::reviewedBy.
 */
class StoreModuleSettingRequest extends FormRequest
{
    use RequiresDeveloper;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'vessel_name' => ['required', 'string', 'max:255'],
            'module' => ['required', 'string', 'in:'.implode(',', ModuleSetting::MODULES)],
            'is_enabled' => ['required', 'boolean'],
        ];
    }

    public function vesselName(): string
    {
        return trim((string) $this->input('vessel_name'));
    }

    public function module(): string
    {
        return (string) $this->input('module');
    }

    public function isEnabled(): bool
    {
        return (bool) $this->input('is_enabled');
    }

    /**
     * The reviewer, derived from the authenticated shore account -- never
     * from the request body. username is NOT NULL on this schema, so it is
     * the stable identifier; name is a defensive fallback.
     */
    public function updatedBy(): string
    {
        $user = $this->user();

        return (string) ($user->username ?? $user->name ?? 'shore');
    }
}
