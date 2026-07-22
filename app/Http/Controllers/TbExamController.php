<?php
// app/Http/Controllers/TbExamController.php

namespace App\Http\Controllers;

use App\Models\TbExam;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class TbExamController extends Controller
{
    /**
     * Display a listing of all exams.
     */
    public function index()
    {
        try {
            $exams = TbExam::all();
            return response()->json([
                'success' => true,
                'data' => $exams
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve exams',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Store a newly created exam.
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'exam_id' => 'required|string|unique:tb_exam,exam_id',
            'vessel_name' => 'required|string|max:255',
            'person_in_charge' => 'required|string|max:255',
            'submitted_by' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'answers' => 'required|array',
            'answers.*' => 'required' // validates each answer is present
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $exam = TbExam::create([
                'exam_id' => $request->exam_id,
                'vessel_name' => $request->vessel_name,
                'person_in_charge' => $request->person_in_charge,
                'submitted_date' => now(),
                'submitted_by' => $request->submitted_by,
                'email' => $request->email,
                'answers' => $request->answers
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Exam created successfully',
                'data' => $exam
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to create exam',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Display the specified exam.
     */
    public function show($id)
    {
        try {
            $exam = TbExam::findOrFail($id);
            return response()->json([
                'success' => true,
                'data' => $exam
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Exam not found'
            ], 404);
        }
    }

    /**
     * Update the specified exam.
     */
    public function update(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'vessel_name' => 'sometimes|string|max:255',
            'person_in_charge' => 'sometimes|string|max:255',
            'submitted_by' => 'sometimes|string|max:255',
            'email' => 'sometimes|email|max:255',
            'answers' => 'sometimes|array'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $exam = TbExam::findOrFail($id);
            $exam->update($request->all());

            return response()->json([
                'success' => true,
                'message' => 'Exam updated successfully',
                'data' => $exam
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update exam',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Remove the specified exam.
     */
    public function destroy($id)
    {
        try {
            $exam = TbExam::findOrFail($id);
            $exam->delete();

            return response()->json([
                'success' => true,
                'message' => 'Exam deleted successfully'
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete exam'
            ], 500);
        }
    }

    /**
     * Get exams by vessel name.
     */
    public function getByVessel($vesselName)
    {
        try {
            $exams = TbExam::where('vessel_name', 'like', "%{$vesselName}%")->get();
            return response()->json([
                'success' => true,
                'data' => $exams
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve exams'
            ], 500);
        }
    }

    /**
     * Get exams by person in charge.
     */
    public function getByPersonInCharge($personName)
    {
        try {
            $exams = TbExam::where('person_in_charge', 'like', "%{$personName}%")->get();
            return response()->json([
                'success' => true,
                'data' => $exams
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve exams'
            ], 500);
        }
    }

    /**
     * Get exams by date range.
     */
    public function getByDateRange(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $exams = TbExam::whereBetween('submitted_date', [
                $request->start_date,
                $request->end_date
            ])->get();

            return response()->json([
                'success' => true,
                'data' => $exams
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve exams'
            ], 500);
        }
    }
}