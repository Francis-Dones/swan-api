<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\BindsVesselToUser;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;

/**
 * POST /api/drill-submissions -- one completed SIRE Readiness Drill.
 *
 * Body:
 *   {"vessel_name": "...", "rank": "...", "submitted_by": "...", "email": "...",
 *    "score": 7, "total": 10,
 *    "answers": [{"question_id": ..., "question_type": "topic"|"requirement",
 *                 "chosen_text": "...", "correct_text": "...", "is_correct": true}, ...],
 *    "submitted_date": "2026-08-25T08:00:00Z"}
 *
 * Crew are pinned to their own vessel by BindsVesselToUser -- any
 * client-supplied vessel_name is discarded before validation, and a crew
 * account with no vessel is refused with a 403. Shore may submit for any
 * vessel_name they send.
 */
class StoreDrillSubmissionRequest extends FormRequest
{
    use BindsVesselToUser;

    public const QUESTION_TYPES = ['topic', 'requirement'];

    public function authorize(): bool
    {
        // Route-level: the whole group sits behind auth:sanctum.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'vessel_name' => ['required', 'string', 'max:255'],
            'rank' => ['required', 'string', 'max:120'],
            'submitted_by' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'score' => ['required', 'integer', 'min:0'],
            'total' => ['required', 'integer', 'min:1', 'max:100'],
            'answers' => ['required', 'array', 'min:1'],
            'answers.*.question_id' => ['required'],
            'answers.*.question_type' => ['required', 'in:'.implode(',', self::QUESTION_TYPES)],
            'answers.*.chosen_text' => ['nullable', 'string'],
            'answers.*.correct_text' => ['nullable', 'string'],
            'answers.*.is_correct' => ['required', 'boolean'],
            // Offline-then-sync: preserves the day the crew actually took the
            // drill, not the day the device happened to reconnect.
            'submitted_date' => ['nullable', 'date'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                // The shape rules above failed, so score/total are not
                // usable ints yet. Nothing here would be meaningful.
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                if ((int) $this->input('score') > (int) $this->input('total')) {
                    $validator->errors()->add('score', 'The score may not be greater than the total.');
                }
            },
        ];
    }

    public function vesselName(): string
    {
        return trim((string) $this->input('vessel_name'));
    }

    public function rank(): string
    {
        return trim((string) $this->input('rank'));
    }

    public function submittedBy(): string
    {
        return trim((string) $this->input('submitted_by'));
    }

    public function emailAddress(): ?string
    {
        $email = $this->input('email');

        return is_string($email) && $email !== '' ? $email : null;
    }

    public function score(): int
    {
        return (int) $this->input('score');
    }

    public function total(): int
    {
        return (int) $this->input('total');
    }

    /** score/total scaled to a whole-number percentage. */
    public function percentage(): int
    {
        $total = $this->total();

        return $total > 0 ? (int) round(($this->score() / $total) * 100) : 0;
    }

    /**
     * @return list<array{question_id: mixed, question_type: string, chosen_text: ?string, correct_text: ?string, is_correct: bool}>
     */
    public function answersPayload(): array
    {
        $answers = [];

        foreach ((array) $this->input('answers') as $entry) {
            $answers[] = [
                'question_id' => $entry['question_id'],
                'question_type' => (string) $entry['question_type'],
                'chosen_text' => isset($entry['chosen_text']) ? (string) $entry['chosen_text'] : null,
                'correct_text' => isset($entry['correct_text']) ? (string) $entry['correct_text'] : null,
                'is_correct' => (bool) $entry['is_correct'],
            ];
        }

        return $answers;
    }

    /** The client-supplied submission time, or null to keep the now() default. */
    public function submittedDate(): ?Carbon
    {
        $value = $this->input('submitted_date');

        return is_string($value) && $value !== '' ? Carbon::parse($value) : null;
    }
}
