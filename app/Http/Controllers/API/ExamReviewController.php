<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReviewExamRequest;
use App\Http\Requests\VesselNameQueryRequest;
use App\Models\TbExam;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Shore-side review of uploaded questionnaires.
 *
 * An upload produces one tb_exam row per person-in-charge, all sharing an
 * upload_batch_id. Shore normally approves or rejects the whole upload at
 * once (the batch endpoint); the per-exam endpoint stays for the portal's
 * existing single-exam buttons.
 */
class ExamReviewController extends Controller
{
    private const DEFAULT_PER_PAGE = 25;

    private const MAX_PER_PAGE = 100;

    /**
     * POST /api/exams/{id}/review
     */
    public function review(ReviewExamRequest $request, $id): JsonResponse
    {
        $exam = TbExam::find($id);

        if (! $exam) {
            return response()->json([
                'success' => false,
                'message' => 'Exam not found',
            ], 404);
        }

        try {
            $exam->update([
                'review_status' => $request->reviewStatus(),
                'reviewed_by' => $request->reviewedBy(),
                'reviewed_at' => now(),
                // Cleared on approval: leaving the remarks of an earlier
                // rejection next to an "approved" badge reads as a fresh
                // complaint about an approved exam.
                'review_remarks' => $request->remarks(),
            ]);
        } catch (\Throwable $e) {
            return $this->failed($e, 'Failed to update review status');
        }

        return response()->json([
            'success' => true,
            'data' => $exam,
        ], 200);
    }

    /**
     * POST /api/exams/batch/{batchId}/review
     *
     * The whole upload moves together, which is what keeps the per-batch
     * status in GET /exams/status unambiguous.
     */
    public function reviewBatch(ReviewExamRequest $request, string $batchId): JsonResponse
    {
        // Uploads always tag their batch with a UUID (ViqController::upload).
        // Reject anything else before it reaches the query -- a non-uuid could
        // only be a probe or a bug, never a real batch.
        if (! Str::isUuid($batchId)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid upload batch id.',
            ], 422);
        }

        try {
            $updated = DB::transaction(fn () => TbExam::query()
                ->where('upload_batch_id', $batchId)
                ->update([
                    'review_status' => $request->reviewStatus(),
                    'reviewed_by' => $request->reviewedBy(),
                    'reviewed_at' => now(),
                    'review_remarks' => $request->remarks(),
                ]));
        } catch (\Throwable $e) {
            return $this->failed($e, 'Failed to update review status');
        }

        if ($updated === 0) {
            return response()->json([
                'success' => false,
                'message' => 'Upload batch not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'updated' => $updated,
        ], 200);
    }

    /**
     * GET /api/exams/status?vessel_name=X
     *
     * One row per upload, newest first: what the ship sees of shore's review
     * queue. Exams predating the batch column (upload_batch_id null) are
     * listed individually so nothing disappears from the history.
     */
    public function vesselStatus(VesselNameQueryRequest $request): JsonResponse
    {
        $vessel = $request->vesselName();

        // Both halves of the union must expose the same columns in the same
        // order. The counts are carried instead of a status string so the
        // mixed-batch rule below can be applied uniformly to both halves.
        $batched = DB::table('tb_exam')
            ->selectRaw('upload_batch_id')
            ->selectRaw('max(submitted_date) as submitted_date')
            ->selectRaw('max(reviewed_at) as reviewed_at')
            ->selectRaw('max(review_remarks) as review_remarks')
            ->selectRaw('count(*) as pic_count')
            ->selectRaw("sum(case when review_status = 'rejected' then 1 else 0 end) as rejected_count")
            ->selectRaw("sum(case when review_status = 'pending' then 1 else 0 end) as pending_count")
            ->selectRaw("sum(case when review_status = 'approved' then 1 else 0 end) as approved_count")
            ->selectRaw('max(id) as sort_id')
            ->where('vessel_name', $vessel)
            ->whereNotNull('upload_batch_id')
            ->groupBy('upload_batch_id');

        $legacy = DB::table('tb_exam')
            ->selectRaw('upload_batch_id')
            ->selectRaw('submitted_date')
            ->selectRaw('reviewed_at')
            ->selectRaw('review_remarks')
            ->selectRaw('1 as pic_count')
            ->selectRaw("case when review_status = 'rejected' then 1 else 0 end as rejected_count")
            ->selectRaw("case when review_status = 'pending' then 1 else 0 end as pending_count")
            ->selectRaw("case when review_status = 'approved' then 1 else 0 end as approved_count")
            ->selectRaw('id as sort_id')
            ->where('vessel_name', $vessel)
            ->whereNull('upload_batch_id');

        try {
            $paginator = DB::query()
                ->fromSub($batched->unionAll($legacy), 'uploads')
                // NULLS LAST: an old row with no submitted_date is not the
                // newest upload, but a plain DESC sorts nulls to the top.
                ->orderByRaw('submitted_date desc nulls last')
                ->orderByDesc('sort_id')
                ->paginate($this->perPage($request));
        } catch (\Throwable $e) {
            return $this->failed($e, 'Failed to retrieve upload status');
        }

        $data = array_map(fn ($row) => [
            'upload_batch_id' => $row->upload_batch_id,
            'submitted_date' => $this->iso($row->submitted_date),
            'review_status' => $this->batchStatus($row),
            'reviewed_at' => $this->iso($row->reviewed_at),
            'review_remarks' => $row->review_remarks,
            'pic_count' => (int) $row->pic_count,
        ], $paginator->items());

        return response()->json([
            'success' => true,
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
            ],
        ], 200);
    }

    /**
     * The status of a whole upload. Its exams move together through the batch
     * endpoint, so they normally agree; a batch reviewed exam-by-exam can
     * disagree, and then the worst outcome wins -- a rejection anywhere means
     * the upload has to be redone.
     */
    private function batchStatus(object $row): string
    {
        if ((int) $row->rejected_count > 0) {
            return 'rejected';
        }

        if ((int) $row->pending_count > 0) {
            return 'pending';
        }

        if ((int) $row->approved_count === (int) $row->pic_count) {
            return 'approved';
        }

        // Only reachable if something wrote a review_status this API does not
        // use. Reporting it as still pending is the safe direction.
        return 'pending';
    }

    private function iso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof CarbonInterface) {
            return $value->toIso8601String();
        }

        return Carbon::parse((string) $value)->toIso8601String();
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

    private function failed(\Throwable $e, string $message): JsonResponse
    {
        Log::error($message, ['exception' => $e]);

        return response()->json([
            'success' => false,
            'message' => $message,
        ], 500);
    }
}
