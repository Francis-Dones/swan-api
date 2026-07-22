<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\InspectionImage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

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
                'image_mime_type' => $imageData['mime_type'],
                'image_size' => $imageData['size'],
                'inspection_type' => $request->inspection_type,
                'inspection_location' => $request->inspection_location,
                'inspector_name' => $request->inspector_name,
                'remarks' => $request->remarks,
                'inspection_date' => now(),
                'detection_status' => $detectionResult ? ($detectionResult['success'] ? 'passed' : 'failed') : null,
                'detection_confidence' => $detectionResult['confidence'] ?? null
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Image saved successfully',
                'data' => [
                    'id' => $inspectionImage->id,
                    'vessel_name' => $inspectionImage->vessel_name,  // ADDED
                    'image_name' => $inspectionImage->image_name,
                    'image_size' => $inspectionImage->image_size,
                    'inspection_location' => $inspectionImage->inspection_location,
                    'created_at' => $inspectionImage->created_at,
                    'detection' => $detectionResult
                ]
            ], 201);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to save image: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Upload multiple images (Group Inspection)
     */
    public function uploadGroupImages(Request $request)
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
                'vessel_name' => 'nullable|string|max:255',  // ADDED
                'inspection_id' => 'required|string|max:50',
                'images' => 'required|array|min:1',
                'images.*.image' => 'required|string',
                'images.*.image_name' => 'nullable|string|max:255',
                'images.*.inspection_type' => 'nullable|string|max:100',
                'images.*.inspection_location' => 'nullable|string|max:255',
                'images.*.remarks' => 'nullable|string',
                'inspector_name' => 'nullable|string|max:150',
                'enable_detection' => 'nullable|boolean'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            // Check if images array is empty
            if (empty($request->images) || count($request->images) == 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'No images provided. Please provide at least one image.'
                ], 400);
            }

            $uploadedImages = [];
            $failedImages = [];
            $detectionEnabled = $request->enable_detection !== false;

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

                    if (!$imageData) {
                        $failedImages[] = [
                            'index' => $index,
                            'image_name' => $imageItem['image_name'] ?? 'unknown',
                            'error' => 'Invalid base64 image format'
                        ];
                        continue;
                    }

                    // Check image size limit
                    if ($imageData['size'] > 10 * 1024 * 1024) {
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

                        if (!$detectionResult['success']) {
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
                        'vessel_name' => $request->vessel_name,  // ADDED
                        'inspection_id' => $request->inspection_id,
                        'image_name' => $imageItem['image_name'] ?? $imageData['filename'],
                        'image_data' => $imageData['base64'],
                        'image_mime_type' => $imageData['mime_type'],
                        'image_size' => $imageData['size'],
                        'inspection_type' => $imageItem['inspection_type'] ?? $request->inspection_type,
                        'inspection_location' => $inspectionLocation,
                        'inspector_name' => $request->inspector_name,
                        'remarks' => $imageItem['remarks'] ?? null,
                        'inspection_date' => now(),
                        'detection_status' => $detectionResult ? ($detectionResult['success'] ? 'passed' : 'failed') : null,
                        'detection_confidence' => $detectionResult['confidence'] ?? null
                    ]);

                    $uploadedImages[] = [
                        'id' => $inspectionImage->id,
                        'vessel_name' => $inspectionImage->vessel_name,  // ADDED
                        'image_name' => $inspectionImage->image_name,
                        'image_size' => $inspectionImage->image_size,
                        'detection' => $detectionResult ? 'passed' : 'not_applicable'
                    ];

                } catch (\Exception $e) {
                    $failedImages[] = [
                        'index' => $index,
                        'image_name' => $imageItem['image_name'] ?? 'unknown',
                        'error' => $e->getMessage()
                    ];
                }
            }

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

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to upload: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Detect and validate image location against requested ship area
     */
    private function detectAndValidateImageLocation($base64Image, $requestedLocation)
    {
        // List of valid ship areas for matching
        $validShipAreas = [
            'Bow Area',
            'Hull Forward Starboard',
            'Hull Forward Port',
            'Hull Aft Starboard',
            'Hull Aft Port',
            'Transom',
            'Forecastle Port',
            'Forecastle Starboard',
            'Windlass',
            'Forward Main Deck',
            'Forward Pipe Rack',
            'Mooring Winch',
            'Hose Crane (Overall)',
            'Hose Crane Winch',
            'Starboard Manifold (Aft→Fwd)',
            'Starboard Manifold (Fwd→Aft)',
            'Aft Main Deck',
            'Aft Pipe Rack',
            'Poop Deck',
            'Emergency Towing Storage',
            'Emergency Towing Deployment',
            'Lifeboat and Davit',
            'Emergency Generator',
            'Engine Room (Main Engine)',
            'Generator Engine',
            'Oil Filtering Equipment',
            'Incinerator',
            'Boiler (Front)',
            'Boiler (Top)',
            'Purifier Room',
            'Main Engine Control',
            'Steering Gear Room',
            'Main Steering Gear',
            'Cargo Tank Dome',
            'Deepwell Pump Motors',
            'Compressor/Motor Room'
        ];

        // Normalize requested location for comparison
        $normalizedRequested = trim($requestedLocation);

        // Check if requested location is valid
        if (!in_array($normalizedRequested, $validShipAreas)) {
            return [
                'success' => false,
                'message' => 'Invalid inspection location',
                'details' => [
                    'requested' => $requestedLocation,
                    'valid_areas' => $validShipAreas
                ]
            ];
        }

        try {
            // Call object detection service
            $detectedObjects = $this->callObjectDetectionService($base64Image);

            // Check if detected objects match the requested location
            $matchResult = $this->matchDetectedObjectsWithLocation($detectedObjects, $normalizedRequested);

            if (!$matchResult['matched']) {
                return [
                    'success' => false,
                    'message' => "Image does not match requested location: {$requestedLocation}",
                    'details' => [
                        'requested_location' => $requestedLocation,
                        'detected_objects' => array_slice($detectedObjects, 0, 10), // Limit for response
                        'matched_keywords' => $matchResult['matched_keywords'],
                        'confidence' => $matchResult['confidence']
                    ],
                    'confidence' => $matchResult['confidence']
                ];
            }

            return [
                'success' => true,
                'message' => "Image validated successfully for location: {$requestedLocation}",
                'details' => [
                    'requested_location' => $requestedLocation,
                    'detected_objects' => array_slice($detectedObjects, 0, 10),
                    'matched_keywords' => $matchResult['matched_keywords']
                ],
                'confidence' => $matchResult['confidence']
            ];

        } catch (\Exception $e) {
            \Log::error('Object detection failed: ' . $e->getMessage());

            // Fail the request if detection is enabled but service fails
            return [
                'success' => false,
                'message' => 'Object detection service error: ' . $e->getMessage(),
                'details' => ['error' => $e->getMessage()]
            ];
        }
    }

    /**
     * Call external object detection API (Google Cloud Vision)
     * You can replace this with your own AI service
     */
    private function callObjectDetectionService($base64Image)
    {
        // Remove data:image prefix if present
        $imageData = preg_replace('#^data:image/\w+;base64,#i', '', $base64Image);

        // Check if API key is configured
        $apiKey = config('services.google.cloud_vision_api_key');

        if (!$apiKey) {
            // Fallback: Use mock detection for testing
            return $this->mockDetectionService($base64Image);
        }

        $url = "https://vision.googleapis.com/v1/images:annotate?key={$apiKey}";

        $payload = [
            'requests' => [
                [
                    'image' => [
                        'content' => $imageData
                    ],
                    'features' => [
                        [
                            'type' => 'OBJECT_LOCALIZATION',
                            'maxResults' => 20
                        ],
                        [
                            'type' => 'LABEL_DETECTION',
                            'maxResults' => 20
                        ]
                    ]
                ]
            ]
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            throw new \Exception("CURL Error: {$curlError}");
        }

        if ($httpCode !== 200) {
            \Log::error('Vision API Error Response: ' . $response);
            throw new \Exception("Vision API returned status {$httpCode}");
        }

        $result = json_decode($response, true);

        if (isset($result['responses'][0]['error'])) {
            throw new \Exception("Vision API Error: " . $result['responses'][0]['error']['message']);
        }

        // Extract detected objects and labels
        $detectedObjects = [];

        if (isset($result['responses'][0]['localizedObjectAnnotations'])) {
            foreach ($result['responses'][0]['localizedObjectAnnotations'] as $object) {
                $detectedObjects[] = [
                    'name' => strtolower($object['name']),
                    'confidence' => $object['score']
                ];
            }
        }

        if (isset($result['responses'][0]['labelAnnotations'])) {
            foreach ($result['responses'][0]['labelAnnotations'] as $label) {
                $detectedObjects[] = [
                    'name' => strtolower($label['description']),
                    'confidence' => $label['score']
                ];
            }
        }

        return $detectedObjects;
    }

    /**
     * Mock detection service for testing when no API key is configured
     */
    private function mockDetectionService($base64Image)
    {
        // This is a mock service for testing purposes
        // Replace with your actual AI detection logic

        // For demo, return common ship-related objects
        return [
            ['name' => 'ship', 'confidence' => 0.95],
            ['name' => 'deck', 'confidence' => 0.88],
            ['name' => 'equipment', 'confidence' => 0.75],
            ['name' => 'metal structure', 'confidence' => 0.82],
            ['name' => 'industrial', 'confidence' => 0.79]
        ];
    }

    /**
     * Match detected objects with requested location keywords
     */
    private function matchDetectedObjectsWithLocation($detectedObjects, $requestedLocation)
    {
        // Define keywords for each ship area
        $locationKeywords = [
            'Bow Area' => ['bow', 'anchor', 'forward', 'bow thruster', 'hawse pipe'],
            'Hull Forward Starboard' => ['hull', 'forward', 'starboard', 'right side', 'plating', 'hull forward right'],
            'Hull Forward Port' => ['hull', 'forward', 'port', 'left side', 'plating', 'hull forward left'],
            'Hull Aft Starboard' => ['hull', 'aft', 'starboard', 'right side', 'plating', 'hull aft right'],
            'Hull Aft Port' => ['hull', 'aft', 'port', 'left side', 'plating', 'hull aft left'],
            'Transom' => ['transom', 'stern', 'aft', 'rear', 'stern plate'],
            'Forecastle Port' => ['forecastle', 'fo\'c\'sle', 'port', 'forward deck', 'left forward', 'forecastle left'],
            'Forecastle Starboard' => ['forecastle', 'fo\'c\'sle', 'starboard', 'forward deck', 'right forward', 'forecastle right'],
            'Windlass' => ['windlass', 'anchor windlass', 'chain locker', 'anchor chain'],
            'Forward Main Deck' => ['forward deck', 'main deck forward', 'foredeck', 'cargo deck forward'],
            'Forward Pipe Rack' => ['pipe rack forward', 'pipes forward', 'pipe storage', 'forward piping'],
            'Mooring Winch' => ['mooring winch', 'winch', 'mooring line', 'capstan', 'mooring drum'],
            'Hose Crane (Overall)' => ['hose crane', 'crane', 'hose handling crane', 'pedestal crane'],
            'Hose Crane Winch' => ['hose crane winch', 'winch drum', 'hose winch', 'crane winch'],
            'Starboard Manifold (Aft→Fwd)' => ['manifold', 'starboard manifold', 'piping manifold', 'cargo manifold', 'manifold valves'],
            'Starboard Manifold (Fwd→Aft)' => ['manifold', 'starboard manifold', 'piping manifold', 'cargo manifold', 'manifold valves'],
            'Aft Main Deck' => ['aft deck', 'main deck aft', 'poop deck area', 'rear deck'],
            'Aft Pipe Rack' => ['pipe rack aft', 'pipes aft', 'pipe storage aft', 'aft piping'],
            'Poop Deck' => ['poop deck', 'aft deck', 'stern deck', 'poop'],
            'Emergency Towing Storage' => ['emergency towing', 'towing storage', 'towing gear stored', 'towing bracket'],
            'Emergency Towing Deployment' => ['emergency towing', 'towing deployment', 'towing pennant', 'towing cable deployed'],
            'Lifeboat and Davit' => ['lifeboat', 'davit', 'lifeboat davit', 'rescue boat', 'life raft station'],
            'Emergency Generator' => ['emergency generator', 'gen set', 'emergency gen', 'standby generator'],
            'Engine Room (Main Engine)' => ['main engine', 'engine room', 'diesel engine', 'propulsion engine', 'engine block'],
            'Generator Engine' => ['generator', 'genset', 'generator engine', 'auxiliary engine'],
            'Oil Filtering Equipment' => ['oil filter', 'filtering equipment', 'lube oil filter', 'fuel oil filter', 'purifier'],
            'Incinerator' => ['incinerator', 'burner', 'waste incinerator', 'combustion chamber'],
            'Boiler (Front)' => ['boiler front', 'boiler control panel', 'boiler front view', 'burner front'],
            'Boiler (Top)' => ['boiler top', 'boiler drum', 'steam drum', 'boiler crown'],
            'Purifier Room' => ['purifier', 'fuel purifier', 'lube oil purifier', 'centrifuge', 'purifier room'],
            'Main Engine Control' => ['engine control', 'control console', 'ecr', 'engine control room', 'monitoring panel'],
            'Steering Gear Room' => ['steering gear', 'rudder control', 'steering room', 'hydraulic steering'],
            'Main Steering Gear' => ['steering gear', 'rudder actuator', 'steering ram', 'main steering'],
            'Cargo Tank Dome' => ['cargo dome', 'tank dome', 'pv valve', 'cargo hatch', 'tank lid'],
            'Deepwell Pump Motors' => ['deepwell pump', 'pump motor', 'cargo pump', 'deep well pump'],
            'Compressor/Motor Room' => ['compressor', 'air compressor', 'motor room', 'compressor room', 'air plant']
        ];

        $keywords = $locationKeywords[$requestedLocation] ?? [];

        if (empty($keywords)) {
            return [
                'matched' => false,
                'matched_keywords' => [],
                'match_count' => 0,
                'required_matches' => 1,
                'confidence' => 0,
                'matches' => []
            ];
        }

        $matchedKeywords = [];
        $totalConfidence = 0;
        $matches = [];

        foreach ($detectedObjects as $object) {
            $objectName = strtolower($object['name']);
            $confidence = $object['confidence'] ?? 0;

            foreach ($keywords as $keyword) {
                $keywordLower = strtolower($keyword);
                if (strpos($objectName, $keywordLower) !== false ||
                    similar_text($objectName, $keywordLower) > strlen($keywordLower) * 0.7) {

                    if (!in_array($keyword, $matchedKeywords)) {
                        $matchedKeywords[] = $keyword;
                        $matches[] = [
                            'detected' => $objectName,
                            'keyword' => $keyword,
                            'confidence' => $confidence
                        ];
                        $totalConfidence += $confidence;
                    }
                    break;
                }
            }
        }

        // Count unique matches
        $matchCount = count($matchedKeywords);
        $requiredMatches = min(2, count($keywords));

        // Calculate overall confidence
        $averageConfidence = $matchCount > 0 ? $totalConfidence / $matchCount : 0;

        // Determine if matched
        $matched = ($matchCount >= $requiredMatches && $averageConfidence > 0.5) ||
                   ($matchCount > 0 && $averageConfidence > 0.7);

        return [
            'matched' => $matched,
            'matched_keywords' => $matchedKeywords,
            'match_count' => $matchCount,
            'required_matches' => $requiredMatches,
            'confidence' => round($averageConfidence, 2),
            'matches' => $matches
        ];
    }

    /**
     * Check if inspection has images
     */
    public function hasImages($inspectionId)
    {
        try {
            $count = InspectionImage::where('inspection_id', $inspectionId)
                ->where('is_active', true)
                ->count();

            return response()->json([
                'success' => true,
                'has_images' => $count > 0,
                'total_images' => $count
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to check images'
            ], 500);
        }
    }

    /**
     * Get images by inspection with pagination
     */
    public function getByInspection($inspectionId, Request $request)
    {
        try {
            $perPage = $request->get('per_page', 15);

            $images = InspectionImage::where('inspection_id', $inspectionId)
                ->where('is_active', true)
                ->orderBy('inspection_date', 'desc')
                ->paginate($perPage);

            if ($images->isEmpty()) {
                return response()->json([
                    'success' => true,
                    'message' => 'No images found for this inspection',
                    'data' => [],
                    'total' => 0
                ]);
            }

            return response()->json([
                'success' => true,
                'data' => $images,
                'total' => $images->total()
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch images'
            ], 500);
        }
    }

    /**
     * Get all images by vessel
     */
    public function getByVessel($vesselId)
    {
        try {
            $images = InspectionImage::where('vessel_id', $vesselId)
                ->where('is_active', true)
                ->orderBy('inspection_date', 'desc')
                ->get();

            if ($images->isEmpty()) {
                return response()->json([
                    'success' => true,
                    'message' => 'No images found for this vessel',
                    'count' => 0,
                    'data' => []
                ]);
            }

            return response()->json([
                'success' => true,
                'count' => $images->count(),
                'data' => $images
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch images'
            ], 500);
        }
    }

    /**
     * Get image with full base64 data
     */
    public function getImage($id)
    {
        try {
            $image = InspectionImage::findOrFail($id);

            if (!$image->is_active) {
                return response()->json([
                    'success' => false,
                    'message' => 'Image not found or已被删除'
                ], 404);
            }

            // Add full base64 with mime type prefix
            $image->full_base64 = 'data:' . $image->image_mime_type . ';base64,' . $image->image_data;

            return response()->json([
                'success' => true,
                'data' => $image
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Image not found'
            ], 404);
        }
    }

    /**
     * Delete image
     */
    public function deleteImage($id)
    {
        try {
            $image = InspectionImage::findOrFail($id);

            if (!$image->is_active) {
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

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete image: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete all images by inspection
     */
    public function deleteByInspection($inspectionId)
    {
        try {
            $count = InspectionImage::where('inspection_id', $inspectionId)
                ->where('is_active', true)
                ->update(['is_active' => false]);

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

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete images'
            ], 500);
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
