<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/exams/{id}/review and POST /api/exams/batch/{batchId}/review.
 *
 * Body as the portal's ApiService::reviewExam sends it:
 *   {"action": "approve"|"reject", "reviewed_by": "...", "remarks": "..."}
 */
class ReviewExamRequest extends FormRequest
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
            'action' => ['required', 'string', 'in:approve,reject'],
            'reviewed_by' => ['required', 'string', 'max:255'],
            // required_if is an implicit rule, so it still fires when the
            // value is null -- `nullable` only lets an approval omit it.
            'remarks' => ['required_if:action,reject', 'nullable', 'string', 'max:2000'],
        ];
    }

    /** 'approved' | 'rejected' */
    public function reviewStatus(): string
    {
        return $this->input('action') === 'approve' ? 'approved' : 'rejected';
    }

    public function remarks(): ?string
    {
        $remarks = $this->input('remarks');

        return is_string($remarks) && $remarks !== '' ? $remarks : null;
    }

    public function reviewedBy(): string
    {
        return (string) $this->input('reviewed_by');
    }
}
