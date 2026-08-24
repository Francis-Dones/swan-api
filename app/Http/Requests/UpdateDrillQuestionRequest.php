<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RequiresShore;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /api/drill-questions/{id} -- shore-only (RequiresShore). Fields are
 * `sometimes` so a partial update is allowed, but each provided field is now
 * validated (the endpoint previously saved $request->all() unchecked).
 */
class UpdateDrillQuestionRequest extends FormRequest
{
    use RequiresShore;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'question' => ['sometimes', 'required', 'string'],
            'option_a' => ['sometimes', 'required', 'string'],
            'option_b' => ['sometimes', 'required', 'string'],
            'option_c' => ['sometimes', 'nullable', 'string'],
            'option_d' => ['sometimes', 'nullable', 'string'],
            'correct_answer' => ['sometimes', 'required', 'in:A,B,C,D'],
        ];
    }
}
