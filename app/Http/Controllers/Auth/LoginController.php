<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class LoginController extends Controller
{
    // ================= REGISTER =================
    public function register(Request $request)
    {
        // Validate input
        $request->validate([
            'username' => 'required|string|unique:users,username',
            'email' => 'required|email|unique:users,email',
            'password' => ['required', 'confirmed', Password::min(8)],
            'address' => 'nullable|string',
            'age' => 'nullable|integer|min:1',
            'vessel_name' => 'nullable|string|max:255', // Added vessel_name validation
        ]);

        // Create user with hashed password
        $user = User::create([
            'username' => $request->username,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'address' => $request->address,
            'age' => $request->age,
            'vessel_name' => $request->vessel_name, // Added vessel_name
        ]);

        // Create token
        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'status' => 'success',
            'message' => 'Registration successful',
            'data' => [
                'user' => $user,
                'token' => $token,
                'token_type' => 'Bearer',
            ]
        ], 201);
    }

    // ================= LOGIN =================
    public function login(Request $request)
    {
        $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ]);

        $field = filter_var($request->username, FILTER_VALIDATE_EMAIL) ? 'email' : 'username';
        $user = User::where($field, $request->username)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid credentials',
            ], 401);
        }

        // Delete previous tokens
        $user->tokens()->delete();

        // Create new token
        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'status' => 'success',
            'message' => 'Login successful',
            'data' => [
                'user' => $user,
                'token' => $token,
                'token_type' => 'Bearer',
            ]
        ], 200);
    }

    // ================= GET AUTHENTICATED USER =================
    public function getUser(Request $request)
    {
        $user = $request->user(); // Automatically from token

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthenticated',
            ], 401);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'user' => $user
            ]
        ], 200);
    }

    // ================= VIEW USER BY ID =================
    public function viewUser($id, Request $request)
    {
        $user = User::find($id);

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'User not found',
            ], 404);
        }

        // Only allow self or admin
        if ($request->user()->id !== $user->id && !$request->user()->is_admin) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized',
            ], 401);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'user' => $user
            ]
        ], 200);
    }

    // ================= UPDATE USERNAME =================
    public function updateUsername(Request $request)
    {
        $request->validate([
            'username' => 'required|string|unique:users,username,' . $request->user()->id,
        ]);

        $user = $request->user();
        $user->username = $request->username;
        $user->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Username updated successfully',
            'data' => [
                'user' => $user
            ]
        ], 200);
    }

    // ================= UPDATE PASSWORD =================
    public function updatePassword(Request $request)
    {
        $request->validate([
            'current_password' => 'required|string',
            'new_password' => ['required', 'confirmed', Password::min(8)],
        ]);

        $user = $request->user();

        // Verify current password
        if (!Hash::check($request->current_password, $user->password)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Current password is incorrect',
            ], 401);
        }

        // Update password
        $user->password = Hash::make($request->new_password);
        $user->save();

        // Optional: Delete all other tokens except current one
        $user->tokens()->where('id', '!=', $user->currentAccessToken()->id)->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Password updated successfully',
        ], 200);
    }

    // ================= UPDATE USER (ALL FIELDS) =================
    public function updateUser(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'username' => 'sometimes|string|unique:users,username,' . $user->id,
            'email' => 'sometimes|email|unique:users,email,' . $user->id,
            'address' => 'nullable|string',
            'age' => 'nullable|integer|min:1',
            'vessel_name' => 'nullable|string|max:255', // Added vessel_name validation
        ]);

        // Update only provided fields
        if ($request->has('username')) {
            $user->username = $request->username;
        }

        if ($request->has('email')) {
            $user->email = $request->email;
        }

        if ($request->has('address')) {
            $user->address = $request->address;
        }

        if ($request->has('age')) {
            $user->age = $request->age;
        }

        if ($request->has('vessel_name')) { // Added vessel_name update
            $user->vessel_name = $request->vessel_name;
        }

        $user->save();

        return response()->json([
            'status' => 'success',
            'message' => 'User updated successfully',
            'data' => [
                'user' => $user
            ]
        ], 200);
    }

    // ================= UPDATE SPECIFIC USER BY ID (ADMIN ONLY) =================
    public function updateUserById($id, Request $request)
    {
        $user = User::find($id);

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'User not found',
            ], 404);
        }

        // Check if authenticated user is admin
        if (!$request->user()->is_admin) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized. Admin access required.',
            ], 403);
        }

        $request->validate([
            'username' => 'sometimes|string|unique:users,username,' . $id,
            'email' => 'sometimes|email|unique:users,email,' . $id,
            'address' => 'nullable|string',
            'age' => 'nullable|integer|min:1',
            'vessel_name' => 'nullable|string|max:255', // Added vessel_name validation
            'password' => ['nullable', 'confirmed', Password::min(8)],
            'is_admin' => 'nullable|boolean',
        ]);

        // Update fields
        if ($request->has('username')) {
            $user->username = $request->username;
        }

        if ($request->has('email')) {
            $user->email = $request->email;
        }

        if ($request->has('address')) {
            $user->address = $request->address;
        }

        if ($request->has('age')) {
            $user->age = $request->age;
        }

        if ($request->has('vessel_name')) { // Added vessel_name update
            $user->vessel_name = $request->vessel_name;
        }

        if ($request->has('is_admin')) {
            $user->is_admin = $request->is_admin;
        }

        if ($request->has('password') && $request->password) {
            $user->password = Hash::make($request->password);
        }

        $user->save();

        return response()->json([
            'status' => 'success',
            'message' => 'User updated successfully by admin',
            'data' => [
                'user' => $user
            ]
        ], 200);
    }

    // ================= LOGOUT =================
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Logged out successfully'
        ], 200);
    }
}
