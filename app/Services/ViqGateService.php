<?php

namespace App\Services;

use App\Models\ViqAnswer;
use App\Support\PicMatcher;
use Illuminate\Support\Facades\DB;

/**
 * The upload gate: may this vessel's questionnaire be submitted yet?
 *
 * A questionnaire is one document per vessel filled in by several ranks, so
 * no single device can decide this -- the server owns the answer, and the app
 * only displays it.
 */
class ViqGateService
{
    /**
     * @param  list<string>|null  $answeredQuestionIds  The question_ids already
     *         answered for the open cycle. Callers that have just SELECTed the
     *         vessel's open answers FOR UPDATE pass them in so the gate is
     *         evaluated against the exact rows they hold locked; everyone else
     *         passes null and the gate reads them itself.
     * @return array{total:int, answered:int, can_upload:bool, missing:list<string>,
     *               missing_by_pic:array<string, list<string>>, missing_count:int}
     */
    public function status(string $vesselName, ?array $answeredQuestionIds = null): array
    {
        $vessel = trim($vesselName);

        // Only active questions are gated on. A question retired after it was
        // answered must not keep an upload blocked, and a retired unanswered
        // one must not block it either.
        $active = DB::table('viq_questions')
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['question_id', 'category']);

        $categoryOf = [];
        foreach ($active as $question) {
            $categoryOf[$question->question_id] = $question->category;
        }

        $total = count($categoryOf);

        if ($answeredQuestionIds === null) {
            $answeredQuestionIds = ViqAnswer::query()
                ->where('vessel_name', $vessel)
                ->where('status', ViqAnswer::STATUS_OPEN)
                ->pluck('question_id')
                ->all();
        }

        // Answers to questions outside the active set do not count towards
        // the gate -- otherwise a stale answer could satisfy it.
        $answeredSet = array_intersect_key(
            array_flip($answeredQuestionIds),
            $categoryOf
        );

        $answered = count($answeredSet);

        $missing = [];
        foreach ($categoryOf as $questionId => $category) {
            if (! isset($answeredSet[$questionId])) {
                $missing[] = $questionId;
            }
        }

        $missingByPic = [];
        foreach (PicMatcher::picOptions() as $pic) {
            // Every rank is listed, empty ones included, so the app can render
            // a stable "what each rank still owes" panel. A question tagged to
            // several ranks appears under each of them -- whoever answers it
            // first clears it for all.
            $missingByPic[$pic] = array_values(array_filter(
                $missing,
                fn (string $questionId) => PicMatcher::matches($categoryOf[$questionId], $pic)
            ));
        }

        return [
            'total' => $total,
            'answered' => $answered,
            // total === 0 would otherwise let an empty question bank pass the
            // gate and upload nothing at all.
            'can_upload' => $total > 0 && $answered >= $total,
            'missing' => $missing,
            'missing_by_pic' => $missingByPic,
            'missing_count' => count($missing),
        ];
    }
}
