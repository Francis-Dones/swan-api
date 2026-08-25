<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDrillSubmissionRequest;
use App\Models\DrillSubmission;
use App\Support\VesselScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * SIRE Readiness Drill submissions -- results only.
 *
 * The rank-based practice quiz's question bank is bundled client-side (both
 * app and portal); this controller only stores and lists completed results
 * for shore's drill-results page. Crew are scoped to their own vessel via
 * VesselScope, mirroring the existing VIQ/exam controllers.
 */
class DrillSubmissionController extends Controller
{
    private const DEFAULT_PER_PAGE = 25;

    private const MAX_PER_PAGE = 100;

    /**
     * POST /api/drill-submissions
     */
    public function store(StoreDrillSubmissionRequest $request): JsonResponse
    {
        try {
            $submission = DB::transaction(fn () => DrillSubmission::create([
                'vessel_name' => $request->vesselName(),
                'rank' => $request->rank(),
                'submitted_by' => $request->submittedBy(),
                'email' => $request->emailAddress(),
                'score' => $request->score(),
                'total' => $request->total(),
                'percentage' => $request->percentage(),
                'answers' => $request->answersPayload(),
                'submitted_date' => $request->submittedDate() ?? now(),
            ]));
        } catch (\Throwable $e) {
            return $this->failed($e, 'Failed to store drill submission');
        }

        return response()->json([
            'success' => true,
            'data' => $submission,
        ], 201);
    }

    /**
     * GET /api/drill-submissions
     *
     * Paginated, newest first. Crew scoped to their own vessel; shore see
     * every vessel. Optional filters, all AND'd:
     *   - vessel_name   exact match (shore only; ignored for crew, who are
     *                   already pinned to their own)
     *   - rank          exact match
     *   - submitted_by  partial, case-insensitive, LIKE-escaped
     *   - date_from/date_to  bounds on submitted_date (date-only comparison)
     */
    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'vessel_name' => ['nullable', 'string', 'max:255'],
            'rank' => ['nullable', 'string', 'max:120'],
            'submitted_by' => ['nullable', 'string', 'max:255'],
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
            $query = DrillSubmission::query();

            // Crew are pinned to their own vessel; shore see every vessel
            // unless they narrow it with ?vessel_name=.
            $this->scopeToVessel($query, $request);

            if (VesselScope::isShore($request->user())) {
                $vesselName = trim((string) $request->input('vessel_name', ''));

                if ($vesselName !== '') {
                    $query->where('vessel_name', $vesselName);
                }
            }

            $rank = trim((string) $request->input('rank', ''));

            if ($rank !== '') {
                $query->where('rank', $rank);
            }

            $submittedBy = trim((string) $request->input('submitted_by', ''));

            if ($submittedBy !== '') {
                $op = $this->likeOperator($query);
                $query->whereRaw(
                    "submitted_by $op ? escape '!'",
                    ['%'.$this->escapeLike($submittedBy).'%']
                );
            }

            if ($dateFrom = $request->input('date_from')) {
                $query->whereDate('submitted_date', '>=', $dateFrom);
            }

            if ($dateTo = $request->input('date_to')) {
                $query->whereDate('submitted_date', '<=', $dateTo);
            }

            return $this->paginated($query, $request);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Failed to retrieve drill submissions');
        }
    }

    /**
     * GET /api/drill-submissions/{id}
     *
     * Full row, answers included. Crew can only see their own vessel's (a
     * cross-vessel id is a 404, not a 403 -- they may not learn it exists).
     */
    public function show(Request $request, $id): JsonResponse
    {
        $submission = DrillSubmission::find($id);

        if (! $submission || ! $this->visibleTo($submission, $request)) {
            return response()->json([
                'success' => false,
                'message' => 'Drill submission not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $submission,
        ], 200);
    }

    /**
     * Paginate a query into the standard {success, data, meta} envelope,
     * newest submission first, excluding the heavy `answers` column.
     */
    private function paginated(Builder $query, Request $request): JsonResponse
    {
        $paginator = $query->select(DrillSubmission::LIST_COLUMNS)
            ->orderBy('submitted_date', 'desc')
            ->orderBy('id', 'desc')
            ->paginate($this->perPage($request));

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
     * Clamped to 1..100 -- paginate(0) divides by zero in lastPage().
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
     * May this caller see this submission? Shore always; crew only their own
     * vessel.
     */
    private function visibleTo(DrillSubmission $submission, Request $request): bool
    {
        $user = $request->user();

        if (VesselScope::isShore($user)) {
            return true;
        }

        return $submission->vessel_name === VesselScope::crewVessel($user);
    }

    /**
     * Case-insensitive LIKE: ILIKE on Postgres (production), plain LIKE on
     * the SQLite the test suite uses (its LIKE is already case-insensitive
     * for ASCII). Both honour the `ESCAPE '!'` clause the caller attaches.
     */
    private function likeOperator(Builder $query): string
    {
        return $query->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
    }

    /**
     * Escape the LIKE metacharacters so a user-supplied term matches
     * literally. Escape character is '!' (see TbExamController for why not
     * backslash -- PDO emulated-prepare on Postgres miscounts placeholders).
     */
    private function escapeLike(string $term): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
    }

    /**
     * Log the real exception, return a message that leaks nothing. A
     * deliberate HTTP abort (e.g. the 403 for a vessel-less crew account) is
     * re-thrown, not swallowed into a 500.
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
