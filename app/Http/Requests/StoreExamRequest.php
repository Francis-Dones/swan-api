<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\BindsVesselToUser;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Extracted verbatim from TbExamController@store's inline Validator::make.
 * Rules are unchanged -- deliberately not tightened.
 *
 * BindsVesselToUser pins vessel_name to the account before validation: crew
 * cannot create an exam tagged to another vessel (transparent to the Flutter
 * client, which sends its own vessel anyway); shore may set any vessel_name.
 */
class StoreExamRequest extends FormRequest
{
    use BindsVesselToUser;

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
            'exam_id' => 'required|string|unique:tb_exam,exam_id',
            'vessel_name' => 'required|string|max:255',
            'person_in_charge' => 'required|string|max:255',
            'submitted_by' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'answers' => 'required|array',
            'answers.*' => 'required', // validates each answer is present
        ];
    }
}
