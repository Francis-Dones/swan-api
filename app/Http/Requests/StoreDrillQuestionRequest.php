<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RequiresShore;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/drill-questions -- shore-only (RequiresShore). Reads stay open to
 * any authenticated user; creating a question does not.
 */
class StoreDrillQuestionRequest extends FormRequest
{
    use RequiresShore;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'question' => ['required', 'string'],
            'option_a' => ['required', 'string'],
            'option_b' => ['required', 'string'],
            'option_c' => ['nullable', 'string'],
            'option_d' => ['nullable', 'string'],
            'correct_answer' => ['required', 'in:A,B,C,D'],
        ];
    }
}
