<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\BindsVesselToUser;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;

/**
 * POST /api/viq/upload -- submit a vessel's completed questionnaire for
 * shore review. Field lengths follow the tb_exam columns the upload writes.
 *
 * Crew are pinned to their own vessel by BindsVesselToUser; shore names the
 * vessel explicitly.
 */
class ViqUploadRequest extends FormRequest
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
            'submitted_by' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            // Offline-then-sync: preserves the day the crew actually submitted
            // the questionnaire, not the day the device happened to reconnect.
            'submitted_date' => ['nullable', 'date'],
        ];
    }

    public function vesselName(): string
    {
        return trim((string) $this->input('vessel_name'));
    }

    /**
     * The client-supplied submission time, or null to keep the now() default.
     */
    public function submittedDate(): ?Carbon
    {
        $value = $this->input('submitted_date');

        return is_string($value) && $value !== '' ? Carbon::parse($value) : null;
    }
}
