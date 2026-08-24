<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RequiresShore;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/exams/{id}/review and POST /api/exams/batch/{batchId}/review.
 *
 * Shore-only (RequiresShore): a crew token is refused with a 403.
 *
 * Body as the portal's ApiService::reviewExam sends it:
 *   {"action": "approve"|"reject", "remarks": "..."}
 *
 * reviewed_by is NOT accepted from the body -- it was client-spoofable. The
 * reviewer is derived server-side from the authenticated shore account (see
 * reviewedBy()); any reviewed_by a client sends is ignored.
 */
class ReviewExamRequest extends FormRequest
{
    use RequiresShore;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', 'in:approve,reject'],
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

    /**
     * The reviewer, derived from the authenticated shore account -- never from
     * the request body. username is NOT NULL on this schema, so it is the
     * stable identifier; name is a defensive fallback.
     */
    public function reviewedBy(): string
    {
        $user = $this->user();

        return (string) ($user->username ?? $user->name ?? 'shore');
    }
}
