<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\BindsVesselToUser;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * POST /api/viq/answers
 *
 * Body, exactly as AnswerStore.saveAnswers sends it:
 *   {"vessel_name": "...", "person_in_charge": "...",
 *    "answers": {"2.1.1": {"answer": "Yes", "remarks": ""}, ...}}
 */
class StoreViqAnswersRequest extends FormRequest
{
    use BindsVesselToUser;

    /** The three buttons the app offers. Nothing else is an answer. */
    public const ANSWERS = ['Yes', 'No', 'N/A'];

    private const MAX_ANSWERS = 500;

    private const MAX_REMARKS = 5000;

    public function authorize(): bool
    {
        // Route-level: the whole group sits behind auth:sanctum.
        return true;
    }

    /**
     * The answers map itself is NOT validated with wildcard rules here.
     *
     * Question ids are dotted ("2.1.1"), and Laravel addresses nested data
     * with dot notation, so a rule like `answers.*.answer` never matches the
     * key `answers.2.1.1.answer` (three segments where the wildcard allows
     * one) and would silently validate nothing at all. The map is checked
     * item by item in after() instead, against the raw array.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'vessel_name' => ['required', 'string', 'max:255'],
            // viq_answers.answered_by_pic is varchar(120); a longer value
            // would reach Postgres and blow up as a 500 instead of a 422.
            'person_in_charge' => ['required', 'string', 'max:120'],
            'answers' => ['required', 'array', 'min:1', 'max:'.self::MAX_ANSWERS],
            // Offline-then-sync: the crew may have answered this section before
            // the device had a connection. When sent, this is stored instead of
            // now() so the questionnaire keeps the day it was actually answered.
            'answered_at' => ['nullable', 'date'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                // The shape rules above failed, so `answers` is not a usable
                // array (and may be huge). Nothing here would be meaningful.
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $answers = $this->input('answers');
                $questionIds = [];

                foreach ($answers as $key => $entry) {
                    // A JSON key that looks like an integer arrives as an int.
                    $questionId = (string) $key;

                    if ($questionId === '') {
                        $validator->errors()->add('answers', 'An answer was sent with an empty question_id.');

                        continue;
                    }

                    $questionIds[] = $questionId;

                    if (! is_array($entry)) {
                        $validator->errors()->add(
                            "answers.{$questionId}",
                            'Each answer must be an object with an "answer" field.'
                        );

                        continue;
                    }

                    $answer = $entry['answer'] ?? null;

                    if (! is_string($answer) || ! in_array($answer, self::ANSWERS, true)) {
                        $validator->errors()->add(
                            "answers.{$questionId}.answer",
                            'The answer must be one of: '.implode(', ', self::ANSWERS).'.'
                        );
                    }

                    $remarks = $entry['remarks'] ?? null;

                    if ($remarks !== null && ! is_string($remarks)) {
                        $validator->errors()->add("answers.{$questionId}.remarks", 'The remarks must be a string.');
                    } elseif (is_string($remarks) && mb_strlen($remarks) > self::MAX_REMARKS) {
                        $validator->errors()->add(
                            "answers.{$questionId}.remarks",
                            'The remarks may not be greater than '.self::MAX_REMARKS.' characters.'
                        );
                    }
                }

                // An id the question bank does not know would be stored and
                // then never counted by the gate -- a silent black hole. The
                // check is against the whole bank, not just the active rows:
                // a question retired after it was answered is still a real
                // question and re-saving it must not fail.
                if ($questionIds !== []) {
                    $known = DB::table('viq_questions')
                        ->whereIn('question_id', $questionIds)
                        ->pluck('question_id')
                        ->all();

                    $unknown = array_values(array_diff(array_unique($questionIds), $known));

                    if ($unknown !== []) {
                        $validator->errors()->add(
                            'answers',
                            'Unknown question_id(s): '.implode(', ', $unknown)
                        );
                    }
                }
            },
        ];
    }

    /**
     * The answers map, normalised and ordered by question_id.
     *
     * The ordering is not cosmetic: two concurrent saves that touch the same
     * questions insert/lock them in the same order, which is what keeps them
     * from deadlocking each other.
     *
     * @return array<string, array{answer: string, remarks: string|null}>
     */
    public function answersPayload(): array
    {
        $payload = [];

        foreach ($this->input('answers') as $key => $entry) {
            $remarks = $entry['remarks'] ?? null;

            $payload[(string) $key] = [
                'answer' => (string) $entry['answer'],
                // '' arrives as null (ConvertEmptyStringsToNull); either way
                // an empty remark is stored as NULL, never as ''.
                'remarks' => is_string($remarks) && $remarks !== '' ? $remarks : null,
            ];
        }

        ksort($payload, SORT_STRING);

        return $payload;
    }

    public function vesselName(): string
    {
        return trim((string) $this->input('vessel_name'));
    }

    public function personInCharge(): string
    {
        return trim((string) $this->input('person_in_charge'));
    }

    /**
     * The client-supplied answer time, or null to keep the now() default.
     */
    public function answeredAt(): ?Carbon
    {
        $value = $this->input('answered_at');

        return is_string($value) && $value !== '' ? Carbon::parse($value) : null;
    }
}
