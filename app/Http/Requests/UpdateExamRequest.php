<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Extracted verbatim from TbExamController@update's inline Validator::make.
 * Rules are unchanged -- deliberately not tightened.
 */
class UpdateExamRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Route-level: the whole /exams group sits behind auth:sanctum.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'vessel_name' => 'sometimes|string|max:255',
            'person_in_charge' => 'sometimes|string|max:255',
            'submitted_by' => 'sometimes|string|max:255',
            'email' => 'sometimes|email|max:255',
            'answers' => 'sometimes|array',
        ];
    }
}
