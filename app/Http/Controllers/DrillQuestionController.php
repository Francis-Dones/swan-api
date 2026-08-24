<?php

namespace App\Http\Controllers;

use App\Models\DrillQuestion;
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

    // POST /api/drill-questions
    public function store(Request $request)
    {
        $validated = $request->validate([
            'question' => 'required|string',
            'option_a' => 'required|string',
            'option_b' => 'required|string',
            'option_c' => 'nullable|string',
            'option_d' => 'nullable|string',
            'correct_answer' => 'required|in:A,B,C,D',
        ]);

        $question = DrillQuestion::create($request->all());

        return response()->json([
            'message' => 'Question created successfully.',
            'data' => $question
        ], 201);
    }

    // PUT /api/drill-questions/{id}
    public function update(Request $request, $id)
    {
        $question = DrillQuestion::find($id);

        if (!$question) {
            return response()->json([
                'message' => 'Question not found.'
            ], 404);
        }

        $question->update($request->all());

        return response()->json([
            'message' => 'Question updated successfully.',
            'data' => $question
        ]);
    }

    // DELETE /api/drill-questions/{id}
    public function destroy($id)
    {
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
