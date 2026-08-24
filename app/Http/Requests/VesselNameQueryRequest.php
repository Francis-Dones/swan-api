<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\BindsVesselToUser;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The `?vessel_name=` query string shared by GET /viq/answers,
 * GET /viq/status and GET /exams/status.
 *
 * Shore must name the vessel explicitly (the questionnaire is per vessel, and
 * silently answering for the wrong one is worse than a 422). Crew are pinned
 * to their own vessel by BindsVesselToUser before validation, so the value
 * they send is never trusted.
 */
class VesselNameQueryRequest extends FormRequest
{
    use BindsVesselToUser;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'vessel_name' => ['required', 'string', 'max:255'],
        ];
    }

    public function vesselName(): string
    {
        return trim((string) $this->input('vessel_name'));
    }
}
