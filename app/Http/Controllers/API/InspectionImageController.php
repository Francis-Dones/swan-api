<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\InspectionImage;
use App\Support\VesselScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class InspectionImageController extends Controller
{
    private const MAX_IMAGE_BYTES = 10 * 1024 * 1024;

    /** Hard cap on one group upload -- each row carries a base64 blob. */
    private const MAX_GROUP_IMAGES = 50;

    private const DEFAULT_PER_PAGE = 25;

    private const MAX_PER_PAGE = 100;

    /**
     * Store base64 image to database (SINGLE UPLOAD)
     */
    public function storeBase64Image(Request $request): JsonResponse
    {
        try {
            // Check if request has data
            if ($request->isMethod('post') && empty($request->all())) {
                return response()->json([
                    'success' => false,
                    'message' => 'No data received. Please provide image data.'
                ], 400);
            }

            // Validate request
            $validator = Validator::make($request->all(), [
                'vessel_id' => 'required|integer',
                'vessel_name' => 'nullable|string|max:255',
                'inspection_id' => 'required|string|max:50',
                'image' => 'required|string',
                'image_name' => 'nullable|string|max:255',
                'inspection_type' => 'nullable|string|max:100',
                'inspection_location' => 'nullable|string|max:255',
                'inspector_name' => 'nullable|string|max:150',
                'remarks' => 'nullable|string',
                'inspection_date' => 'nullable|date',
                'enable_detection' => 'nullable|boolean',
                // Similarity score computed on the device.
                'client_detection_status' => 'nullable|in:match,weak,skipped',
                'client_detection_confidence' => 'nullable|numeric|between:0,1',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            // Crew are pinned to their own vessel; the claimed vessel_name is
            // discarded. Resolved before any image work so an unassigned crew
            // account is refused early.
            $vesselName = $this->effectiveVesselName($request);

            // Check if image is empty or invalid
            if (empty($request->image) || $request->image == 'data:image/jpeg;base64,...') {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid or empty image data. Please provide a valid base64 image.'
                ], 400);
            }

            // Process base64 image
            $imageData = $this->processBase64Image($request->image);

            if (! $imageData) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid base64 image format. Please check your image data.'
                ], 400);
            }

            // Check if image size is within limit (max 10MB)
            if ($imageData['size'] > self::MAX_IMAGE_BYTES) {
                return response()->json([
                    'success' => false,
                    'message' => 'Image size exceeds 10MB limit. Please compress your image.'
                ], 400);
            }

            // Start from whatever the client measured on-device.
            $detectionStatus = $request->input('client_detection_status');
            $detectionConfidence = $this->scaleClientConfidence(
                $request->input('client_detection_confidence')
            );

            $detectionResult = null;

            if ($this->serverDetectionEnabled($request) && $request->inspection_location) {
                $detectionResult = $this->detectAndValidateImageLocation(
                    $imageData['base64'],
                    $request->inspection_location
                );

                if (! $detectionResult['success']) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Image validation failed: ' . $detectionResult['message'],
                        'detection_details' => $detectionResult['details']
                    ], 400);
                }

                // A server verdict supersedes the client's own score.
                $detectionStatus = 'passed';
                $detectionConfidence = $this->numericConfidence($detectionResult);
            }

            // Create record
            $inspectionImage = InspectionImage::create([
                'vessel_id' => $request->vessel_id,
                'vessel_name' => $vesselName,
                'inspection_id' => $request->inspection_id,
                'image_name' => $request->image_name ?? $imageData['filename'],
                'image_data' => $imageData['base64'],
                // Was 'mime_type', a column that does not exist -- the value was
                // silently dropped and the NOT NULL image_mime_type blew up.
                'image_mime_type' => $imageData['mime_type'],
                'image_size' => $imageData['size'],
                'inspection_type' => $request->inspection_type,
                'inspection_location' => $request->inspection_location,
                'inspector_name' => $request->inspector_name,
                'remarks' => $request->remarks,
                'inspection_date' => $this->resolveInspectionDate($request->input('inspection_date')),
                'detection_status' => $detectionStatus,
                'detection_confidence' => $detectionConfidence,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Image uploaded successfully.',
                'data' => $inspectionImage,
                'detection_details' => $detectionResult['details'] ?? null
            ], 201);

        } catch (\Throwable $e) {
            // A deliberate 403 (crew with no vessel) is not an error to swallow.
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            Log::error('storeBase64Image error', ['exception' => $e]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to store image'
            ], 500);
        }
    }

    /**
     * Upload multiple images (Group Inspection)
     */
    public function uploadGroupImages(Request $request): JsonResponse
    {
        try {
            // Check if request has data
            if ($request->isMethod('post') && empty($request->all())) {
                return response()->json([
                    'success' => false,
                    'message' => 'No data received. Please provide images data.'
                ], 400);
            }

            $validator = Validator::make($request->all(), [
                'vessel_id' => 'required|integer',
                'vessel_name' => 'nullable|string|max:255',
                'inspection_id' => 'required|string|max:50',
                'images' => 'required|array|min:1|max:' . self::MAX_GROUP_IMAGES,
                'images.*.image' => 'required|string',
                'images.*.image_name' => 'nullable|string|max:255',
                'images.*.inspection_type' => 'nullable|string|max:100',
                'images.*.inspection_location' => 'nullable|string|max:255',
                'images.*.remarks' => 'nullable|string',
                'inspector_name' => 'nullable|string|max:150',
                'inspection_date' => 'nullable|date',
                'enable_detection' => 'nullable|boolean'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $uploadedImages = [];
            $failedImages = [];
            $detectionEnabled = $this->serverDetectionEnabled($request);

            // Crew are pinned to their own vessel; the claimed vessel_name is
            // discarded. Resolved before the transaction so an unassigned crew
            // account is refused early.
            $vesselName = $this->effectiveVesselName($request);

            // One inspection date for the whole group.
            $inspectionDate = $this->resolveInspectionDate($request->input('inspection_date'));

            // Atomic: a driver-level failure part way through the loop must not
            // leave half a group inserted.
            DB::transaction(function () use ($request, $detectionEnabled, $inspectionDate, $vesselName, &$uploadedImages, &$failedImages) {
                foreach ($request->images as $index => $imageItem) {
                    // Check if image field is empty
                    if (empty($imageItem['image']) || $imageItem['image'] == 'data:image/jpeg;base64,...') {
                        $failedImages[] = [
                            'index' => $index,
                            'image_name' => $imageItem['image_name'] ?? 'unknown',
                            'error' => 'Empty or invalid image data'
                        ];
                        continue;
                    }

                    try {
                        $imageData = $this->processBase64Image($imageItem['image']);

                        if (! $imageData) {
                            $failedImages[] = [
                                'index' => $index,
                                'image_name' => $imageItem['image_name'] ?? 'unknown',
                                'error' => 'Invalid base64 image format'
                            ];
                            continue;
                        }

                        // Check image size limit
                        if ($imageData['size'] > self::MAX_IMAGE_BYTES) {
                            $failedImages[] = [
                                'index' => $index,
                                'image_name' => $imageItem['image_name'] ?? $imageData['filename'],
                                'error' => 'Image size exceeds 10MB limit'
                            ];
                            continue;
                        }

                        // Object Detection for each image if location specified
                        $detectionResult = null;
                        $inspectionLocation = $imageItem['inspection_location'] ?? $request->inspection_location ?? null;

                        if ($detectionEnabled && $inspectionLocation) {
                            $detectionResult = $this->detectAndValidateImageLocation(
                                $imageData['base64'],
                                $inspectionLocation
                            );

                            if (! $detectionResult['success']) {
                                $failedImages[] = [
                                    'index' => $index,
                                    'image_name' => $imageItem['image_name'] ?? $imageData['filename'],
                                    'error' => 'Detection failed: ' . $detectionResult['message'],
                                    'detection_details' => $detectionResult['details']
                                ];
                                continue;
                            }
                        }

                        $inspectionImage = InspectionImage::create([
                            'vessel_id' => $request->vessel_id,
                            'vessel_name' => $vesselName,
                            'inspection_id' => $request->inspection_id,
                            'image_name' => $imageItem['image_name'] ?? $imageData['filename'],
                            'image_data' => $imageData['base64'],
                            'image_mime_type' => $imageData['mime_type'],
                            'image_size' => $imageData['size'],
                            'inspection_type' => $imageItem['inspection_type'] ?? $request->inspection_type,
                            'inspection_location' => $inspectionLocation,
                            'inspector_name' => $request->inspector_name,
                            'remarks' => $imageItem['remarks'] ?? null,
                            'inspection_date' => $inspectionDate,
                            'detection_status' => $detectionResult ? 'passed' : null,
                            // detection_confidence is numeric(5,2); Claude
                            // answers "high"/"medium"/"low", which is not.
                            'detection_confidence' => $this->numericConfidence($detectionResult),
                        ]);

                        $uploadedImages[] = [
                            'id' => $inspectionImage->id,
                            'vessel_name' => $inspectionImage->vessel_name,
                            'image_name' => $inspectionImage->image_name,
                            'image_size' => $inspectionImage->image_size,
                            'image_mime_type' => $inspectionImage->image_mime_type,
                            'inspection_date' => $inspectionImage->inspection_date,
                            'detection' => $detectionResult ? 'passed' : 'not_applicable'
                        ];

                    } catch (QueryException $e) {
                        // Must NOT be swallowed: inside a Postgres transaction
                        // every subsequent statement would fail with "current
                        // transaction is aborted". Let it roll the batch back.
                        throw $e;
                    } catch (\Exception $e) {
                        $failedImages[] = [
                            'index' => $index,
                            'image_name' => $imageItem['image_name'] ?? 'unknown',
                            'error' => 'Could not process image'
                        ];

                        Log::error('uploadGroupImages item error', ['index' => $index, 'exception' => $e]);
                    }
                }
            });

            // Return response based on upload results
            if (count($uploadedImages) == 0 && count($failedImages) > 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'All images failed to upload',
                    'data' => [
                        'total_uploaded' => 0,
                        'total_failed' => count($failedImages),
                        'failed_images' => $failedImages
                    ]
                ], 400);
            }

            if (count($uploadedImages) > 0 && count($failedImages) > 0) {
                return response()->json([
                    'success' => true,
                    'message' => "Partially uploaded: " . count($uploadedImages) . " succeeded, " . count($failedImages) . " failed",
                    'data' => [
                        'total_uploaded' => count($uploadedImages),
                        'total_failed' => count($failedImages),
                        'uploaded_images' => $uploadedImages,
                        'failed_images' => $failedImages
                    ]
                ], 207);
            }

            return response()->json([
                'success' => true,
                'message' => "Successfully uploaded " . count($uploadedImages) . " images",
                'data' => [
                    'total_uploaded' => count($uploadedImages),
                    'total_failed' => 0,
                    'uploaded_images' => $uploadedImages,
                    'failed_images' => []
                ]
            ], 201);

        } catch (\Throwable $e) {
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            Log::error('uploadGroupImages error', ['exception' => $e]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to upload images'
            ], 500);
        }
    }

    /**
     * Check if inspection has images
     */
    public function hasImages(Request $request, $inspectionId): JsonResponse
    {
        try {
            $query = InspectionImage::where('inspection_id', $inspectionId)
                ->where('is_active', true);

            // Crew only see their own vessel: an inspection id belonging to
            // another vessel simply counts zero, the same empty treatment the
            // other image endpoints give.
            $this->scopeToVessel($query, $request);

            $count = $query->count();

            return response()->json([
                'success' => true,
                'has_images' => $count > 0,
                'total_images' => $count
            ]);

        } catch (\Throwable $e) {
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            Log::error('hasImages error', ['exception' => $e]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to check images'
            ], 500);
        }
    }

    /**
     * Get images by inspection with pagination.
     *
     * Never returns image_data -- use GET /inspection-images/{id} (image_url)
     * for the blob.
     */
    public function getByInspection($inspectionId, Request $request): JsonResponse
    {
        try {
            $query = InspectionImage::where('inspection_id', $inspectionId)
                ->where('is_active', true);

            // Crew see only their own vessel's images.
            $this->scopeToVessel($query, $request);

            return $this->paginatedList($query, $request);

        } catch (\Throwable $e) {
            // A deliberate 403 (crew with no vessel) is not an error to swallow.
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            Log::error('getByInspection error', ['exception' => $e]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch images'
            ], 500);
        }
    }

    /**
     * Get all images by vessel, optionally narrowed by ?vessel_name=.
     */
    /**
     * List images the caller may see, keyed on vessel_name (the real identity --
     * vessel_id is a dead column, all rows carry 1 and there is no vessels table).
     * Shore sees all; crew is scoped to their own vessel. Optional ?vessel_name=.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $query = InspectionImage::where('is_active', true);

            $vesselName = $request->input('vessel_name');
            if (is_string($vesselName) && trim($vesselName) !== '') {
                $query->where('vessel_name', trim($vesselName));
            }

            $this->scopeToVessel($query, $request);

            return $this->paginatedList($query, $request);

        } catch (\Throwable $e) {
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            Log::error('inspection images index error', ['exception' => $e]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch images'
            ], 500);
        }
    }

    /**
     * Distinct vessel_name values present in inspection_images, for the portal's
     * image vessel picker. Scoped: shore sees all, crew only its own.
     */
    public function vesselNames(Request $request): JsonResponse
    {
        try {
            $query = InspectionImage::where('is_active', true)
                ->whereNotNull('vessel_name')
                ->where('vessel_name', '!=', '');

            $this->scopeToVessel($query, $request);

            $names = $query->distinct()
                ->orderBy('vessel_name')
                ->pluck('vessel_name')
                ->values();

            return response()->json([
                'success' => true,
                'data' => $names,
            ], 200);

        } catch (\Throwable $e) {
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            Log::error('inspection images vesselNames error', ['exception' => $e]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch vessels'
            ], 500);
        }
    }

    public function getByVessel($vesselId, Request $request): JsonResponse
    {
        try {
            $query = InspectionImage::where('vessel_id', $vesselId)
                ->where('is_active', true);

            $vesselName = $request->input('vessel_name');

            if (is_string($vesselName) && trim($vesselName) !== '') {
                $query->where('vessel_name', trim($vesselName));
            }

            // Crew see only their own vessel's images, whatever vessel_id or
            // ?vessel_name= was asked for.
            $this->scopeToVessel($query, $request);

            return $this->paginatedList($query, $request);

        } catch (\Throwable $e) {
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            Log::error('getByVessel error', ['exception' => $e]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch images'
            ], 500);
        }
    }

    /**
     * Get image with full base64 data. The only endpoint that returns the blob.
     */
    public function getImage(Request $request, $id): JsonResponse
    {
        $image = InspectionImage::find($id);

        // Cross-vessel access by crew is a 404, not a 403: they may not learn
        // the row exists.
        if (! $image || ! $image->is_active || ! $this->visibleTo($image, $request)) {
            return response()->json([
                'success' => false,
                'message' => 'Image not found'
            ], 404);
        }

        // Add full base64 with mime type prefix
        $image->full_base64 = 'data:' . $image->image_mime_type . ';base64,' . $image->image_data;

        return response()->json([
            'success' => true,
            'data' => $image
        ]);
    }

    /**
     * Delete image
     */
    public function deleteImage(Request $request, $id): JsonResponse
    {
        try {
            $image = InspectionImage::find($id);

            // Cross-vessel crew never learn the row exists -- 404 before the
            // already-deleted branch.
            if (! $image || ! $this->visibleTo($image, $request)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Image not found'
                ], 404);
            }

            if (! $image->is_active) {
                return response()->json([
                    'success' => false,
                    'message' => 'Image already deleted'
                ], 400);
            }

            $image->is_active = false;
            $image->save();

            return response()->json([
                'success' => true,
                'message' => 'Image deleted successfully',
                'data' => [
                    'id' => $image->id,
                    'image_name' => $image->image_name
                ]
            ]);

        } catch (\Throwable $e) {
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            Log::error('deleteImage error', ['exception' => $e]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete image'
            ], 500);
        }
    }

    /**
     * Delete all images by inspection
     */
    public function deleteByInspection(Request $request, $inspectionId): JsonResponse
    {
        try {
            $query = InspectionImage::where('inspection_id', $inspectionId)
                ->where('is_active', true);

            // Crew can only soft-delete their own vessel's images; another
            // vessel's inspection matches nothing and returns 404 below.
            $this->scopeToVessel($query, $request);

            $count = $query->update(['is_active' => false]);

            if ($count == 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'No active images found for this inspection'
                ], 404);
            }

            return response()->json([
                'success' => true,
                'message' => "Deleted {$count} images successfully",
                'data' => ['deleted_count' => $count]
            ]);

        } catch (\Throwable $e) {
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }

            Log::error('deleteByInspection error', ['exception' => $e]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete images'
            ], 500);
        }
    }

    /**
     * Shared list response: every column except image_data, paginated, with an
     * image_url pointing at the single-blob endpoint.
     */
    private function paginatedList(Builder $query, Request $request): JsonResponse
    {
        /** @var LengthAwarePaginator $paginator */
        $paginator = $query->select(InspectionImage::LIST_COLUMNS)
            ->orderBy('inspection_date', 'desc')
            ->orderBy('id', 'desc')
            ->paginate($this->perPage($request));

        $data = collect($paginator->items())
            ->map(function (InspectionImage $image) {
                $row = $image->toArray();
                $row['image_url'] = url('/api/inspection-images/' . $image->id);

                return $row;
            })
            ->all();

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
     * Clamped to 1..100 -- paginate(0) divides by zero in lastPage().
     */
    private function perPage(Request $request): int
    {
        $requested = (int) $request->input('per_page', self::DEFAULT_PER_PAGE);

        return max(1, min($requested, self::MAX_PER_PAGE));
    }

    /**
     * The vessel_name an upload must be stored under.
     *
     * Crew are pinned to their own vessel: any client-supplied vessel_name (or
     * vessel_id) is overridden, so a crew token cannot plant forged "match"
     * evidence into another vessel. A crew account with no vessel is a 403.
     * Shore may store under any vessel_name they send (including null).
     *
     * vessel_id is left as the client sends it: the schema has no account->
     * vessel_id mapping (there is no vessels table; users carry only
     * vessel_name), and every scoped read path keys on vessel_name, so
     * vessel_id is client-advisory and not a scoping boundary.
     */
    private function effectiveVesselName(Request $request): ?string
    {
        $user = $request->user();

        if (VesselScope::isShore($user)) {
            return $request->input('vessel_name');
        }

        return VesselScope::crewVessel($user);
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
     * May this caller see this image? Shore always; crew only their own vessel.
     */
    private function visibleTo(InspectionImage $image, Request $request): bool
    {
        $user = $request->user();

        if (VesselScope::isShore($user)) {
            return true;
        }

        return $image->vessel_name === VesselScope::crewVessel($user);
    }

    private function resolveInspectionDate($value): Carbon
    {
        if ($value === null || $value === '') {
            return Carbon::now();
        }

        // Already validated as `date`, so parse cannot realistically throw --
        // but a bad value must not cost us the upload.
        try {
            return Carbon::parse($value);
        } catch (\Throwable $e) {
            return Carbon::now();
        }
    }

    /**
     * The client reports similarity as 0..1; the column is numeric(5,2), and
     * every stored value so far has been a percentage.
     */
    private function scaleClientConfidence($value): ?float
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        return round(((float) $value) * 100, 2);
    }

    /**
     * Claude answers with "high"/"medium"/"low". That cannot go into a
     * numeric(5,2) column, and trying threw a 22P02 invalid_text_representation
     * mid-insert. Keep only a genuinely numeric confidence.
     */
    private function numericConfidence(?array $detectionResult): ?float
    {
        $confidence = $detectionResult['details']['confidence']
            ?? $detectionResult['confidence']
            ?? null;

        return is_numeric($confidence) ? round((float) $confidence, 2) : null;
    }

    /**
     * Server-side Claude detection is opt-in twice over: the deployment has to
     * enable it (VIQ_SERVER_DETECTION) and the request has to ask for it.
     */
    private function serverDetectionEnabled(Request $request): bool
    {
        return (bool) config('services.viq.server_detection')
            && $request->boolean('enable_detection');
    }

    /**
     * Find reference image in database/vesselImages matching the inspection location
     */
    private function findReferenceImage($inspectionLocation)
    {
        $dir = database_path('vesselImages');

        if (!is_dir($dir)) {
            return null;
        }

        $needle = strtolower(trim($inspectionLocation));
        $files = scandir($dir);

        foreach ($files as $file) {
            if (in_array($file, ['.', '..'])) continue;

            $nameOnly = strtolower(pathinfo($file, PATHINFO_FILENAME));
            $normalized = preg_replace('/^\d+_/', '', $nameOnly); // remove "07_" prefix
            $normalized = str_replace('_', ' ', $normalized);

            if ($normalized === $needle
                || str_contains($normalized, $needle)
                || str_contains($needle, $normalized)) {
                return $dir . DIRECTORY_SEPARATOR . $file;
            }
        }

        return null;
    }

    /**
     * Validate submitted image against reference image for the given inspection location
     * using Claude Vision API (semantic comparison, hindi pixel-exact)
     */
    private function detectAndValidateImageLocation($submittedBase64, $inspectionLocation)
    {
        try {
            $apiKey = config('services.anthropic.key');

            if (empty($apiKey)) {
                return [
                    'success' => true, // fail-open
                    'message' => 'Validation not configured; image accepted without validation.',
                    'details' => null
                ];
            }

            $referencePath = $this->findReferenceImage($inspectionLocation);

            // Walang reference image na nahanap -> huwag i-block ang upload
            if (!$referencePath) {
                return [
                    'success' => true,
                    'message' => 'No reference image found for this location; skipped validation.',
                    'details' => null
                ];
            }

            $referenceBase64 = base64_encode(file_get_contents($referencePath));
            $refExt = strtolower(pathinfo($referencePath, PATHINFO_EXTENSION));
            $refMime = $refExt === 'png' ? 'image/png' : 'image/jpeg';

            $response = Http::timeout(30)->withHeaders([
                'x-api-key' => $apiKey,
                'anthropic-version' => '2023-06-01',
                'content-type' => 'application/json',
            ])->post('https://api.anthropic.com/v1/messages', [
                'model' => 'claude-sonnet-4-6',
                'max_tokens' => 500,
                'messages' => [[
                    'role' => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => "Reference image showing the correct vessel inspection area (\"{$inspectionLocation}\"):"],
                        ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $refMime, 'data' => $referenceBase64]],
                        ['type' => 'text', 'text' => 'Submitted inspection photo:'],
                        ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => $submittedBase64]],
                        ['type' => 'text', 'text' =>
                            "Compare these two images. Ignore differences in camera angle, lighting, weather, zoom level, or time of day. Focus only on whether the submitted image shows the SAME vessel area/component/equipment as the reference (\"{$inspectionLocation}\"), based on visible structures and layout.\n\n" .
                            "Respond ONLY with valid JSON, no markdown fences, no extra text:\n" .
                            '{"is_match": true or false, "confidence": "high" or "medium" or "low", "reason": "brief explanation"}'
                        ]
                    ]
                ]]
            ]);

            if (!$response->successful()) {
                Log::error('Claude validation API error: ' . $response->body());
                return [
                    'success' => true, // fail-open: huwag i-block kung down ang API
                    'message' => 'Validation service unavailable; image accepted without validation.',
                    'details' => null
                ];
            }

            $text = $response->json('content.0.text', '{}');
            $clean = trim(preg_replace('/```json|```/', '', $text));
            $result = json_decode($clean, true);

            if (!is_array($result) || !isset($result['is_match'])) {
                return [
                    'success' => true,
                    'message' => 'Could not parse validation result; image accepted.',
                    'details' => $text
                ];
            }

            if ($result['is_match'] === false) {
                return [
                    'success' => false,
                    'message' => 'Uploaded image does not appear to match the requested inspection location.',
                    'details' => $result
                ];
            }

            return [
                'success' => true,
                'message' => 'Image validated successfully.',
                'details' => $result
            ];

        } catch (\Exception $e) {
            Log::error('Image validation exception: ' . $e->getMessage());
            return [
                'success' => true, // fail-open
                'message' => 'Validation error occurred; image accepted.',
                'details' => null
            ];
        }
    }

    /**
     * Process base64 image
     */
    private function processBase64Image($base64String)
    {
        // Check if string is empty
        if (empty($base64String) || $base64String == 'data:image/jpeg;base64,...') {
            return false;
        }

        // Check if string contains base64 data
        if (preg_match('/^data:image\/(\w+);base64,/', $base64String, $matches)) {
            $extension = strtolower($matches[1]);
            // $matches[0] is the whole "data:image/png;base64," prefix -- that
            // was what used to end up in image_mime_type.
            $mimeType = 'image/' . $extension;
            $base64Data = substr($base64String, strpos($base64String, ',') + 1);
        } else {
            // Assume raw base64 string
            $base64Data = $base64String;
            $extension = 'jpg';
            $mimeType = 'image/jpeg';
        }

        // Decode base64
        $decodedData = base64_decode($base64Data);

        if ($decodedData === false || strlen($decodedData) == 0) {
            return false;
        }

        return [
            'base64' => $base64Data,
            'mime_type' => $mimeType,
            'size' => strlen($decodedData),
            'extension' => $extension,
            'filename' => 'img_' . time() . '_' . Str::random(10) . '.' . $extension
        ];
    }
}
