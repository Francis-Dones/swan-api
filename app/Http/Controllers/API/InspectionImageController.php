<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\InspectionImage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class InspectionImageController extends Controller
{
    /**
     * Store base64 image to database (SINGLE UPLOAD)
     */
    public function storeBase64Image(Request $request)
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
                'vessel_name' => 'nullable|string|max:255',  // ADDED
                'inspection_id' => 'required|string|max:50',
                'image' => 'required|string',
                'image_name' => 'nullable|string|max:255',
                'inspection_type' => 'nullable|string|max:100',
                'inspection_location' => 'nullable|string|max:255',
                'inspector_name' => 'nullable|string|max:150',
                'remarks' => 'nullable|string',
                'enable_detection' => 'nullable|boolean'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            // Check if image is empty or invalid
            if (empty($request->image) || $request->image == 'data:image/jpeg;base64,...') {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid or empty image data. Please provide a valid base64 image.'
                ], 400);
            }

            // Process base64 image
            $imageData = $this->processBase64Image($request->image);

            if (!$imageData) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid base64 image format. Please check your image data.'
                ], 400);
            }

            // Check if image size is within limit (max 10MB)
            if ($imageData['size'] > 10 * 1024 * 1024) {
                return response()->json([
                    'success' => false,
                    'message' => 'Image size exceeds 10MB limit. Please compress your image.'
                ], 400);
            }

            // Object Detection: Compare image with requested location
            $detectionEnabled = $request->enable_detection !== false; // Default enabled
            $detectionResult = null;

            if ($detectionEnabled && $request->inspection_location) {
                $detectionResult = $this->detectAndValidateImageLocation(
                    $imageData['base64'],
                    $request->inspection_location
                );

                if (!$detectionResult['success']) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Image validation failed: ' . $detectionResult['message'],
                        'detection_details' => $detectionResult['details']
                    ], 400);
                }
            }

            // Create record
            $inspectionImage = InspectionImage::create([
                'vessel_id' => $request->vessel_id,
                'vessel_name' => $request->vessel_name,  // ADDED
                'inspection_id' => $request->inspection_id,
                'image_name' => $request->image_name ?? $imageData['filename'],
                'image_data' => $imageData['base64'],
                'mime_type' => $imageData['mime_type'],
                'image_size' => $imageData['size'],
                'inspection_type' => $request->inspection_type,
                'inspection_location' => $request->inspection_location,
                'inspector_name' => $request->inspector_name,
                'remarks' => $request->remarks,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Image uploaded successfully.',
                'data' => $inspectionImage,
                'detection_details' => $detectionResult['details'] ?? null
            ], 201);

        } catch (\Exception $e) {
            Log::error('storeBase64Image error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to store image: ' . $e->getMessage()
            ], 500);
        }
    }

    /* ============================================================
     * =====>  PASTE MO DITO YUNG IBANG EXISTING METHODS MO  <=====
     * ============================================================
     * Hal: storeMultipleImages(), listImages(), deleteImages(), atbp.
     * Ito yung mga method na nawawala/na-cut sa content na naipasa
     * mo sa akin. I-copy paste mo lang sila DITO, sa pagitan ng
     * comment block na ito, para kumpleto na yung file.
     * ============================================================ */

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
                'x-api-key' => env('ANTHROPIC_API_KEY'),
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
            $mimeType = $matches[0];
            $extension = $matches[1];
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
