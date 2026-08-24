<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreDrillQuestionRequest;
use App\Http\Requests\UpdateDrillQuestionRequest;
use App\Models\DrillQuestion;
use App\Support\VesselScope;
use Illuminate\Http\Request;

class DrillQuestionController extends Controller
{
    // GET /api/drill-questions
    public function index()
    {
        return response()->json(DrillQuestion::orderBy('id', 'desc')->get());
    }

    // GET /api/drill-questions/{id}
    public function show($id)
    {
        $question = DrillQuestion::find($id);

        if (!$question) {
            return response()->json([
                'message' => 'Question not found.'
            ], 404);
        }

        return response()->json($question);
    }

    // POST /api/drill-questions (shore only -- see StoreDrillQuestionRequest)
    public function store(StoreDrillQuestionRequest $request)
    {
        // validated(), not all(): only the checked fields reach the model.
        $question = DrillQuestion::create($request->validated());

        return response()->json([
            'message' => 'Question created successfully.',
            'data' => $question
        ], 201);
    }

    // PUT /api/drill-questions/{id} (shore only -- see UpdateDrillQuestionRequest)
    public function update(UpdateDrillQuestionRequest $request, $id)
    {
        $question = DrillQuestion::find($id);

        if (!$question) {
            return response()->json([
                'message' => 'Question not found.'
            ], 404);
        }

        $question->update($request->validated());

        return response()->json([
            'message' => 'Question updated successfully.',
            'data' => $question
        ]);
    }

    // DELETE /api/drill-questions/{id} (shore only)
    public function destroy(Request $request, $id)
    {
        // No body to validate, so the shore gate is inline rather than in a
        // FormRequest. Same 403 envelope as the store/update requests.
        if (! VesselScope::isShore($request->user())) {
            return response()->json([
                'success' => false,
                'message' => 'This action is unauthorized.',
            ], 403);
        }

        $question = DrillQuestion::find($id);

        if (!$question) {
            return response()->json([
                'message' => 'Question not found.'
            ], 404);
        }

        $question->delete();

        return response()->json([
            'message' => 'Question deleted successfully.'
        ]);
    }
}
