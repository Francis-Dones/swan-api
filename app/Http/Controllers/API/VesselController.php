<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VesselController extends Controller
{
    /**
     * The vessel the authenticated user belongs to.
     *
     * The Flutter client parses this exact shape, so the envelope here stays
     * {"status":"success","data":{"vessel_name": <string|null>}} -- do not
     * fold it into the {"success":...} envelope used elsewhere.
     */
    public function current(Request $request): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => [
                'vessel_name' => $request->user()->vessel_name,
            ],
        ], 200);
    }
}
