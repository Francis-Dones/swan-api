<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreViqAnswersRequest;
use App\Http\Requests\VesselNameQueryRequest;
use App\Http\Requests\ViqUploadRequest;
use App\Models\TbExam;
use App\Models\ViqAnswer;
use App\Models\ViqQuestion;
use App\Services\ViqGateService;
use App\Support\PicMatcher;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The shared VIQ questionnaire.
 *
 * One vessel's questionnaire is filled in by several persons-in-charge, and
 * many questions are tagged to more than one of them, so the answers live
 * here for the whole open cycle instead of on one device: whoever answers a
 * shared question first, the other ranks see it answered, and the upload is
 * gated until every active question is in.
 */
class ViqController extends Controller
{
    /** Postgres unique_violation. */
    private const UNIQUE_VIOLATION = '23505';

    /** Postgres deadlock_detected. */
    private const DEADLOCK_DETECTED = '40P01';

    /** How many times a colliding random exam_id is regenerated. */
    private const EXAM_ID_ATTEMPTS = 5;

    public function __construct(private readonly ViqGateService $gate)
    {
    }

    /**
     * GET /api/viq/questions[?pic=Chief Engineer]
     *
     * The whole active bank (273 rows), unpaginated -- the app needs all of
     * it to render the questionnaire, and it is small, static reference data.
     *
     * `checksum` covers the rows actually returned, so a client can tell
     * whether its built-in copy of the bank still matches the server's.
     */
    public function questions(Request $request): JsonResponse
    {
        $pic = trim((string) $request->query('pic', ''));

        $query = ViqQuestion::query()->where('is_active', true)->orderBy('id');

        if ($pic !== '') {
            // Unknown/dead PIC literals are not rejected: PicMatcher is a
            // verbatim port of the app's filter, and the app shows an empty
            // questionnaire for those rather than an error.
            $query->whereIn('question_id', PicMatcher::questionIdsForPic($pic));
        }

        $questions = $query->get(['question_id', 'category', 'text', 'section']);

        $pairs = [];
        $data = [];

        foreach ($questions as $question) {
            $data[] = [
                'question_id' => $question->question_id,
                'category' => $question->category,
                'text' => $question->text,
                'section' => $question->section,
            ];

            $pairs[] = $question->question_id.'|'.$question->category;
        }

        sort($pairs, SORT_STRING);

        return response()->json([
            'success' => true,
            'data' => $data,
            'checksum' => sha1(implode('|', $pairs)),
        ], 200);
    }

    /**
     * GET /api/viq/answers?vessel_name=X
     *
     * Every rank's answers for the open cycle, keyed by question_id so the
     * app can merge them straight onto its question list.
     */
    public function answers(VesselNameQueryRequest $request): JsonResponse
    {
        $rows = ViqAnswer::query()
            ->where('vessel_name', $request->vesselName())
            ->where('status', ViqAnswer::STATUS_OPEN)
            ->orderBy('question_id')
            ->get(['question_id', 'answer', 'remarks', 'answered_by_pic', 'answered_by_user', 'answered_at']);

        $data = [];

        foreach ($rows as $row) {
            $data[$row->question_id] = [
                'answer' => $row->answer,
                'remarks' => $row->remarks,
                'answered_by_pic' => $row->answered_by_pic,
                'answered_by_user' => $row->answered_by_user,
                'answered_at' => optional($row->answered_at)->toIso8601String(),
            ];
        }

        return response()->json([
            'success' => true,
            // Cast so an empty result is `{}` and not `[]` -- the map shape
            // stays the same whether or not anything is answered.
            'data' => (object) $data,
        ], 200);
    }

    /**
     * POST /api/viq/answers
     *
     * Saves one rank's section. Answering a question another rank already
     * answered is allowed and reported back in `conflicts` -- the app tells
     * the user their answer replaced somebody else's.
     */
    public function storeAnswers(StoreViqAnswersRequest $request): JsonResponse
    {
        $vessel = $request->vesselName();
        $pic = $request->personInCharge();
        $answers = $request->answersPayload();
        $username = (string) $request->user()->username;
        $answeredAt = $request->answeredAt();

        try {
            $conflicts = $this->persistAnswers($vessel, $pic, $username, $answers, $answeredAt);
        } catch (QueryException $e) {
            if (! $this->isConcurrencyFailure($e)) {
                return $this->failed($e, 'Failed to save answers');
            }

            // Two ranks answering the same question at the same moment: one
            // of them loses the insert to the partial unique index (or the
            // two deadlock). The whole transaction is rolled back by now, so
            // replaying it once is safe -- the second run sees the row that
            // won and turns the insert into an update.
            Log::warning('viq answers: retrying after a concurrent write', [
                'vessel_name' => $vessel,
                'sqlstate' => $e->errorInfo[0] ?? null,
            ]);

            try {
                $conflicts = $this->persistAnswers($vessel, $pic, $username, $answers, $answeredAt);
            } catch (QueryException $retry) {
                if (! $this->isConcurrencyFailure($retry)) {
                    return $this->failed($retry, 'Failed to save answers');
                }

                return response()->json([
                    'success' => false,
                    'message' => 'Another device is saving the same answers. Please try again.',
                ], 409);
            }
        } catch (\Throwable $e) {
            return $this->failed($e, 'Failed to save answers');
        }

        return response()->json([
            'success' => true,
            'saved' => count($answers),
            'conflicts' => $conflicts,
        ], 200);
    }

    /**
     * GET /api/viq/status?vessel_name=X -- the upload gate.
     */
    public function status(VesselNameQueryRequest $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->gatePayload($this->gate->status($request->vesselName())),
        ], 200);
    }

    /**
     * POST /api/viq/upload
     *
     * Turns the open cycle into one tb_exam row per person-in-charge, all
     * tagged with a single upload_batch_id so shore can review the upload as
     * one thing, and closes the answers behind it.
     */
    public function upload(ViqUploadRequest $request): JsonResponse
    {
        $vessel = $request->vesselName();

        try {
            $outcome = DB::transaction(function () use ($request, $vessel) {
                // The gate is re-evaluated against rows held FOR UPDATE, not
                // against a fresh read: that is what makes two simultaneous
                // uploads produce one batch instead of two. The loser's
                // locked SELECT re-checks status='open' after the winner
                // commits, finds nothing, and fails the gate.
                $locked = ViqAnswer::query()
                    ->where('vessel_name', $vessel)
                    ->where('status', ViqAnswer::STATUS_OPEN)
                    ->orderBy('question_id')
                    ->lockForUpdate()
                    ->get();

                $gate = $this->gate->status($vessel, $locked->pluck('question_id')->all());

                if (! $gate['can_upload']) {
                    return ['gate' => $gate];
                }

                $batch = (string) Str::uuid();
                $exams = [];

                foreach ($locked->groupBy('answered_by_pic')->sortKeys() as $pic => $rows) {
                    $exam = $this->createExam([
                        'vessel_name' => $vessel,
                        'person_in_charge' => (string) $pic,
                        // The client's original submission time when it sent
                        // one (offline sync); server time otherwise.
                        'submitted_date' => $request->submittedDate() ?? now(),
                        'submitted_by' => (string) $request->input('submitted_by'),
                        'email' => (string) $request->input('email'),
                        'answers' => $this->answersJson($rows),
                        'review_status' => 'pending',
                        'upload_batch_id' => $batch,
                    ]);

                    $exams[] = [
                        'id' => $exam->id,
                        'person_in_charge' => $exam->person_in_charge,
                        'exam_id' => $exam->exam_id,
                    ];
                }

                ViqAnswer::query()
                    ->whereIn('id', $locked->pluck('id')->all())
                    ->update([
                        'status' => ViqAnswer::STATUS_UPLOADED,
                        'upload_batch_id' => $batch,
                    ]);

                return ['batch' => $batch, 'exams' => $exams];
            });
        } catch (\Throwable $e) {
            return $this->failed($e, 'Failed to upload questionnaire');
        }

        if (isset($outcome['gate'])) {
            return response()->json([
                'success' => false,
                'message' => 'The questionnaire is not complete yet.',
                'data' => $this->gatePayload($outcome['gate']),
            ], 409);
        }

        return response()->json([
            'success' => true,
            'upload_batch_id' => $outcome['batch'],
            'exams' => $outcome['exams'],
            'review_status' => 'pending',
        ], 201);
    }

    // -----------------------------------------------------------------
    // internals
    // -----------------------------------------------------------------

    /**
     * One save, one transaction. Returns the conflicts to report.
     *
     * @param  array<string, array{answer: string, remarks: string|null}>  $answers
     * @return list<array{question_id: string, existing_answer: string, existing_pic: string}>
     */
    private function persistAnswers(
        string $vessel,
        string $pic,
        string $username,
        array $answers,
        ?Carbon $answeredAt = null
    ): array {
        return DB::transaction(function () use ($vessel, $pic, $username, $answers, $answeredAt) {
            // Locked up front, in question_id order: the conflict this reports
            // has to be the same row the write below replaces, and a shared
            // lock order is what stops two overlapping saves deadlocking.
            $existing = ViqAnswer::query()
                ->where('vessel_name', $vessel)
                ->where('status', ViqAnswer::STATUS_OPEN)
                ->whereIn('question_id', array_keys($answers))
                ->orderBy('question_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('question_id');

            $conflicts = [];
            // The client's original answer time when it sent one (offline
            // capture synced later); server time otherwise.
            $now = $answeredAt ?? now();

            foreach ($answers as $questionId => $entry) {
                $prior = $existing->get($questionId);

                // Reported on a change of rank, not on a change of answer: the
                // point is "somebody else owned this question", which is what
                // the app shows the user.
                if ($prior !== null && $prior->answered_by_pic !== $pic) {
                    $conflicts[] = [
                        'question_id' => (string) $questionId,
                        'existing_answer' => $prior->answer,
                        'existing_pic' => $prior->answered_by_pic,
                    ];
                }

                ViqAnswer::updateOrCreate(
                    [
                        'vessel_name' => $vessel,
                        'question_id' => (string) $questionId,
                        'status' => ViqAnswer::STATUS_OPEN,
                    ],
                    [
                        'answer' => $entry['answer'],
                        'remarks' => $entry['remarks'],
                        'answered_by_pic' => $pic,
                        'answered_by_user' => $username,
                        'answered_at' => $now,
                    ]
                );
            }

            return $conflicts;
        });
    }

    /**
     * The answers blob for one PIC's tb_exam row.
     *
     * THE SHAPE IS NOT NEW. It is what the Flutter app has always posted to
     * /exams (_submitQuestionnaireToAPI): a map of question_id to either the
     * bare answer string, or {answer, remarks} when the answer is "No" and
     * there are deficiency remarks. The portal's ExamController@show reads
     * exactly those two forms. Uploading anything else would render as
     * "Not answered" on one side or lose the remarks on the other.
     *
     * Remarks on a Yes/N-A answer are deliberately not emitted, because the
     * app does not emit them either -- they stay on the viq_answers row,
     * which keeps the full record.
     *
     * @param  Collection<int, ViqAnswer>  $rows
     * @return array<string, string|array{answer: string, remarks: string}>
     */
    private function answersJson(Collection $rows): array
    {
        $answers = [];

        foreach ($rows->sortBy('question_id', SORT_STRING) as $row) {
            $remarks = (string) ($row->remarks ?? '');

            $answers[$row->question_id] = ($row->answer === 'No' && $remarks !== '')
                ? ['answer' => $row->answer, 'remarks' => $remarks]
                : $row->answer;
        }

        return $answers;
    }

    /**
     * Creates one exam row, regenerating exam_id if the random suffix has
     * already been used.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function createExam(array $attributes): TbExam
    {
        for ($attempt = 1; $attempt <= self::EXAM_ID_ATTEMPTS; $attempt++) {
            try {
                // A nested DB::transaction is a SAVEPOINT. It is required, not
                // decorative: on Postgres a failed statement aborts the entire
                // enclosing transaction, so catching the duplicate without a
                // savepoint would leave the upload unable to run another
                // statement (25P02) instead of simply retrying.
                return DB::transaction(fn () => TbExam::create(
                    $attributes + ['exam_id' => $this->generateExamId()]
                ));
            } catch (QueryException $e) {
                if ($attempt === self::EXAM_ID_ATTEMPTS || ! $this->isUniqueViolation($e)) {
                    throw $e;
                }

                Log::warning('viq upload: exam_id collision, regenerating', ['attempt' => $attempt]);
            }
        }

        // Unreachable: the loop either returns or rethrows.
        throw new RuntimeException('Could not allocate an exam_id');
    }

    private function generateExamId(): string
    {
        return 'CQ-'.now()->format('Ymd').'-'.strtoupper(Str::random(4));
    }

    /**
     * The client-facing subset of the gate. `missing` (the full id list) is
     * deliberately not exposed -- missing_by_pic already carries it, grouped
     * the way the app displays it.
     *
     * @param  array<string, mixed>  $gate
     * @return array<string, mixed>
     */
    private function gatePayload(array $gate): array
    {
        return [
            'total' => $gate['total'],
            'answered' => $gate['answered'],
            'can_upload' => $gate['can_upload'],
            'missing_count' => $gate['missing_count'],
            'missing_by_pic' => $gate['missing_by_pic'],
        ];
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return $this->sqlState($e) === self::UNIQUE_VIOLATION;
    }

    /**
     * Both outcomes of two devices writing the same answers at once, and both
     * are safe to replay once.
     */
    private function isConcurrencyFailure(QueryException $e): bool
    {
        return in_array($this->sqlState($e), [self::UNIQUE_VIOLATION, self::DEADLOCK_DETECTED], true);
    }

    private function sqlState(QueryException $e): string
    {
        $code = (string) $e->getCode();

        return $code !== '' ? $code : (string) ($e->errorInfo[0] ?? '');
    }

    /**
     * Log the real exception, return a message that leaks nothing.
     */
    private function failed(\Throwable $e, string $message): JsonResponse
    {
        Log::error($message, ['exception' => $e]);

        return response()->json([
            'success' => false,
            'message' => $message,
        ], 500);
    }
}
