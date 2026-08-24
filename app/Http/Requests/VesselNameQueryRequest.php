<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The `?vessel_name=` query string shared by GET /viq/answers,
 * GET /viq/status and GET /exams/status.
 *
 * It is required rather than defaulted to the caller's own vessel: the
 * questionnaire is per vessel, and silently answering for the wrong one is
 * worse than a 422.
 */
class VesselNameQueryRequest extends FormRequest
{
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
