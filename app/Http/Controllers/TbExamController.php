<?php
// app/Http/Controllers/TbExamController.php

namespace App\Http\Controllers;

use App\Http\Requests\StoreExamRequest;
use App\Http\Requests\UpdateExamRequest;
use App\Models\TbExam;
use App\Support\VesselScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class TbExamController extends Controller
{
    /** Postgres unique_violation. */
    private const UNIQUE_VIOLATION = '23505';

    private const DEFAULT_PER_PAGE = 25;

    private const MAX_PER_PAGE = 100;

    /**
     * Display a listing of exams, filtered server-side.
     *
     * The portal used to page this endpoint and then filter/paginate the single
     * page client-side, which silently dropped results for any vessel with more
     * exams than one page. Filtering now happens in the query. All params are
     * optional and combine with AND:
     *   - search         exam_id OR vessel_name OR person_in_charge (ILIKE)
     *   - vessel_name    exact match (ignored for crew, who are pinned to theirs)
     *   - review_status  pending|approved|rejected
     *   - date_from/date_to  bounds on submitted_date (date-only comparison)
     *
     * Crew see only their own vessel's rows regardless of any filter.
     */
    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'search' => ['nullable', 'string', 'max:255'],
            'vessel_name' => ['nullable', 'string', 'max:255'],
            'review_status' => ['nullable', 'in:pending,approved,rejected'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $query = TbExam::query();

            // Crew are pinned to their own vessel; shore see every vessel unless
            // they narrow it with ?vessel_name=.
            $this->scopeToVessel($query, $request);

            if (VesselScope::isShore($request->user())) {
                $vesselName = trim((string) $request->input('vessel_name', ''));

                if ($vesselName !== '') {
                    $query->where('vessel_name', $vesselName);
                }
            }

            $search = trim((string) $request->input('search', ''));

            if ($search !== '') {
                $op = $this->likeOperator($query);
                $like = '%'.$this->escapeLike($search).'%';

                $query->where(function (Builder $q) use ($op, $like) {
                    $q->whereRaw("exam_id $op ? escape '!'", [$like])
                        ->orWhereRaw("vessel_name $op ? escape '!'", [$like])
                        ->orWhereRaw("person_in_charge $op ? escape '!'", [$like]);
                });
            }

            $reviewStatus = (string) $request->input('review_status', '');

            if ($reviewStatus !== '') {
                $query->where('review_status', $reviewStatus);
            }

            if ($dateFrom = $request->input('date_from')) {
                $query->whereDate('submitted_date', '>=', $dateFrom);
            }

            if ($dateTo = $request->input('date_to')) {
                $query->whereDate('submitted_date', '<=', $dateTo);
            }

            return $this->paginated($query, $request);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Failed to retrieve exams');
        }
    }

    /**
     * GET /api/exams/vessels
     *
     * The distinct vessel_name list the caller may see, so the portal's vessel
     * dropdown reflects the whole set rather than one page of exams. Crew get
     * only their own; shore get every vessel that has exams.
     */
    public function vessels(Request $request): JsonResponse
    {
        try {
            $user = $request->user();

            if (! VesselScope::isShore($user)) {
                $vessel = trim((string) $user->vessel_name);

                return response()->json([
                    'success' => true,
                    'data' => $vessel === '' ? [] : [$vessel],
                ], 200);
            }

            $data = TbExam::query()
                ->whereNotNull('vessel_name')
                ->distinct()
                ->orderBy('vessel_name')
                ->pluck('vessel_name')
                ->all();

            return response()->json([
                'success' => true,
                'data' => $data,
            ], 200);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Failed to retrieve vessels');
        }
    }

    /**
     * Store a newly created exam.
     */
    public function store(StoreExamRequest $request): JsonResponse
    {
        try {
            $exam = DB::transaction(fn () => TbExam::create([
                'exam_id' => $request->exam_id,
                'vessel_name' => $request->vessel_name,
                'person_in_charge' => $request->person_in_charge,
                'submitted_date' => now(),
                'submitted_by' => $request->submitted_by,
                'email' => $request->email,
                'answers' => $request->answers,
            ]));

            return response()->json([
                'success' => true,
                'message' => 'Exam created successfully',
                'data' => $exam,
            ], 201);
        } catch (QueryException $e) {
            // The unique rule in StoreExamRequest catches the ordinary
            // duplicate. This is the race: two submissions of the same exam_id
            // both pass validation, then the second one hits the unique index.
            // That used to surface as a 500 with the raw driver message.
            if ($this->isUniqueViolation($e)) {
                Log::warning('Duplicate exam_id rejected', [
                    'exam_id' => $request->exam_id,
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Duplicate exam_id',
                ], 409);
            }

            return $this->failed($e, 'Failed to create exam');
        } catch (\Throwable $e) {
            return $this->failed($e, 'Failed to create exam');
        }
    }

    /**
     * Display the specified exam.
     */
    public function show(Request $request, $id): JsonResponse
    {
        $exam = TbExam::find($id);

        // A crew request for another vessel's exam is a 404, not a 403: the
        // existence of the row is not something they are allowed to learn.
        if (! $exam || ! $this->visibleTo($exam, $request)) {
            return response()->json([
                'success' => false,
                'message' => 'Exam not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $exam,
        ], 200);
    }

    /**
     * Update the specified exam.
     */
    public function update(UpdateExamRequest $request, $id): JsonResponse
    {
        $exam = TbExam::find($id);

        if (! $exam || ! $this->visibleTo($exam, $request)) {
            return response()->json([
                'success' => false,
                'message' => 'Exam not found',
            ], 404);
        }

        try {
            // validated(), not all(): the review-workflow columns are now
            // fillable, and all() would let any caller set review_status.
            $data = $request->validated();

            // Crew may edit their own vessel's exam but never reassign it to
            // another vessel -- drop any vessel_name they try to change.
            if (! VesselScope::isShore($request->user())) {
                unset($data['vessel_name']);
            }

            $exam->update($data);

            return response()->json([
                'success' => true,
                'message' => 'Exam updated successfully',
                'data' => $exam,
            ], 200);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Failed to update exam');
        }
    }

    /**
     * Remove the specified exam.
     */
    public function destroy(Request $request, $id): JsonResponse
    {
        $exam = TbExam::find($id);

        if (! $exam || ! $this->visibleTo($exam, $request)) {
            return response()->json([
                'success' => false,
                'message' => 'Exam not found',
            ], 404);
        }

        try {
            $exam->delete();

            return response()->json([
                'success' => true,
                'message' => 'Exam deleted successfully',
            ], 200);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Failed to delete exam');
        }
    }

    /**
     * Get exams by vessel name.
     */
    public function getByVessel($vesselName, Request $request): JsonResponse
    {
        try {
            $query = TbExam::query();
            $user = $request->user();

            if (VesselScope::isShore($user)) {
                // %/_ in the path segment are escaped so they match literally
                // instead of acting as LIKE wildcards.
                $op = $this->likeOperator($query);
                $query->whereRaw(
                    "vessel_name $op ? escape '!'",
                    ['%'.$this->escapeLike((string) $vesselName).'%']
                );
            } else {
                // Crew ignore the path vessel entirely and see only their own.
                $query->where('vessel_name', VesselScope::crewVessel($user));
            }

            return $this->paginated($query, $request);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Failed to retrieve exams');
        }
    }

    /**
     * Get exams by person in charge.
     */
    public function getByPersonInCharge($personName, Request $request): JsonResponse
    {
        try {
            $query = TbExam::query();

            // Crew are still confined to their own vessel's rows.
            $this->scopeToVessel($query, $request);

            $op = $this->likeOperator($query);
            $query->whereRaw(
                "person_in_charge $op ? escape '!'",
                ['%'.$this->escapeLike((string) $personName).'%']
            );

            return $this->paginated($query, $request);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Failed to retrieve exams');
        }
    }

    /**
     * Get exams by date range.
     *
     * Accepts start_date/end_date or the shorter from/to used by the portal.
     */
    public function getByDateRange(Request $request): JsonResponse
    {
        $range = [
            'start_date' => $request->input('start_date', $request->input('from')),
            'end_date' => $request->input('end_date', $request->input('to')),
        ];

        $validator = Validator::make($range, [
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $query = TbExam::whereBetween('submitted_date', [
                $range['start_date'],
                $range['end_date'],
            ]);

            // Crew are confined to their own vessel's rows within the range.
            $this->scopeToVessel($query, $request);

            return $this->paginated($query, $request);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Failed to retrieve exams');
        }
    }

    /**
     * Paginate a query into the standard {success, data, meta} envelope.
     *
     * The explicit order matters: without one, Postgres is free to return rows
     * in any order, so page 2 could repeat or skip rows from page 1. id ASC is
     * the insertion order clients already saw from the old unordered ::all().
     */
    private function paginated(Builder $query, Request $request): JsonResponse
    {
        $paginator = $query->orderBy('id')->paginate($this->perPage($request));

        return response()->json([
            'success' => true,
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
            ],
        ], 200);
    }

    /**
     * Clamped to 1..100. The lower clamp is not cosmetic: paginate(0) divides
     * by zero when computing lastPage().
     */
    private function perPage(Request $request): int
    {
        $requested = (int) $request->input('per_page', self::DEFAULT_PER_PAGE);

        return max(1, min($requested, self::MAX_PER_PAGE));
    }

    /**
     * Confine a query to the caller's vessel. A no-op for shore; for crew it
     * pins vessel_name to their own account (403 if they have none).
     */
    private function scopeToVessel(Builder $query, Request $request): void
    {
        $user = $request->user();

        if (! VesselScope::isShore($user)) {
            $query->where('vessel_name', VesselScope::crewVessel($user));
        }
    }

    /**
     * May this caller see this exam? Shore always; crew only their own vessel.
     */
    private function visibleTo(TbExam $exam, Request $request): bool
    {
        $user = $request->user();

        if (VesselScope::isShore($user)) {
            return true;
        }

        return $exam->vessel_name === VesselScope::crewVessel($user);
    }

    /**
     * Case-insensitive LIKE: ILIKE on Postgres (production), plain LIKE on the
     * SQLite the test suite uses (its LIKE is already case-insensitive for
     * ASCII). Both honour the `ESCAPE '\'` clause the callers attach.
     */
    private function likeOperator(Builder $query): string
    {
        return $query->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
    }

    /**
     * Escape the LIKE metacharacters so a user-supplied term matches literally.
     *
     * The ESCAPE character is '!' (see the whereRaw clauses), deliberately NOT
     * backslash: PDO's emulated-prepare parser reads a backslash-quote inside a
     * string literal (`escape '\'`) as an escaped quote, miscounts the '?'
     * placeholders, and throws HY093 on Postgres. '!' has no such problem on
     * either Postgres or SQLite. The escape character itself is escaped first.
     */
    private function escapeLike(string $term): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return (string) $e->getCode() === self::UNIQUE_VIOLATION
            || (string) ($e->errorInfo[0] ?? '') === self::UNIQUE_VIOLATION;
    }

    /**
     * Log the real exception, return a message that leaks nothing.
     *
     * A deliberate HTTP abort -- e.g. the 403 raised when a crew account has no
     * vessel -- is re-thrown, not swallowed into a 500: these broad catches are
     * only for unexpected failures, and the abort already carries its status.
     */
    private function failed(\Throwable $e, string $message): JsonResponse
    {
        if ($e instanceof HttpExceptionInterface) {
            throw $e;
        }

        Log::error($message, ['exception' => $e]);

        return response()->json([
            'success' => false,
            'message' => $message,
        ], 500);
    }
}
