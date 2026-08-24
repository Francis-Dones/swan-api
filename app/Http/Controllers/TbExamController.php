<?php
// app/Http/Controllers/TbExamController.php

namespace App\Http\Controllers;

use App\Http\Requests\StoreExamRequest;
use App\Http\Requests\UpdateExamRequest;
use App\Models\TbExam;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class TbExamController extends Controller
{
    /** Postgres unique_violation. */
    private const UNIQUE_VIOLATION = '23505';

    private const DEFAULT_PER_PAGE = 25;

    private const MAX_PER_PAGE = 100;

    /**
     * Display a listing of all exams.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            return $this->paginated(TbExam::query(), $request);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Failed to retrieve exams');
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
    public function show($id): JsonResponse
    {
        $exam = TbExam::find($id);

        if (! $exam) {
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

        if (! $exam) {
            return response()->json([
                'success' => false,
                'message' => 'Exam not found',
            ], 404);
        }

        try {
            // validated(), not all(): the review-workflow columns are now
            // fillable, and all() would let any caller set review_status.
            $exam->update($request->validated());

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
    public function destroy($id): JsonResponse
    {
        $exam = TbExam::find($id);

        if (! $exam) {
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
            return $this->paginated(
                TbExam::where('vessel_name', 'like', "%{$vesselName}%"),
                $request
            );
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
            return $this->paginated(
                TbExam::where('person_in_charge', 'like', "%{$personName}%"),
                $request
            );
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
            return $this->paginated(
                TbExam::whereBetween('submitted_date', [
                    $range['start_date'],
                    $range['end_date'],
                ]),
                $request
            );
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

    private function isUniqueViolation(QueryException $e): bool
    {
        return (string) $e->getCode() === self::UNIQUE_VIOLATION
            || (string) ($e->errorInfo[0] ?? '') === self::UNIQUE_VIOLATION;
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
