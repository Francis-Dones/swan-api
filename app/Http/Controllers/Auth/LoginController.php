<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\VesselScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\PersonalAccessToken;

class LoginController extends Controller
{
    /**
     * How many access tokens a single user may hold at once. Logging in from a
     * sixth device silently evicts the oldest token rather than the tokens of
     * every other device.
     */
    private const MAX_TOKENS_PER_USER = 5;

    /** Fallback device name when the client does not send a usable one. */
    private const DEFAULT_DEVICE_NAME = 'mobile';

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
        $token = $this->issueToken($user, $this->deviceName($request));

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

        // Revoke only THIS device's previous token. The old code deleted every
        // token the user had, so signing in on a phone silently logged the same
        // account out of the portal (and every other device).
        $token = $this->issueToken($user, $this->deviceName($request));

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

    /**
     * Normalise the client-supplied device name into a token name.
     *
     * Never rejects: an unusable value falls back to the default rather than
     * 422-ing a login that would otherwise succeed.
     */
    private function deviceName(Request $request): string
    {
        $raw = $request->input('device_name', self::DEFAULT_DEVICE_NAME);

        // Guards against `device_name[]=x`, which arrives as an array.
        if (! is_string($raw)) {
            return self::DEFAULT_DEVICE_NAME;
        }

        // Strip control characters (\p{C} also covers invisible separators).
        // preg_replace returns null on malformed UTF-8 input.
        $clean = preg_replace('/\p{C}+/u', '', $raw);

        if ($clean === null) {
            return self::DEFAULT_DEVICE_NAME;
        }

        $clean = mb_substr(trim($clean), 0, 100);

        return $clean === '' ? self::DEFAULT_DEVICE_NAME : $clean;
    }

    /**
     * Issue a token for one device, revoking that device's previous token and
     * capping the user at MAX_TOKENS_PER_USER (oldest id evicted first).
     */
    private function issueToken(User $user, string $deviceName): string
    {
        return DB::transaction(function () use ($user, $deviceName) {
            $user->tokens()->where('name', $deviceName)->delete();

            $plainTextToken = $user->createToken($deviceName)->plainTextToken;

            $keep = $user->tokens()
                ->orderByDesc('id')
                ->limit(self::MAX_TOKENS_PER_USER)
                ->pluck('id');

            $user->tokens()->whereNotIn('id', $keep)->delete();

            return $plainTextToken;
        });
    }

    /**
     * The live schema has no is_admin column; authorisation is expressed by
     * users.role (varchar, NOT NULL, default 'user'). Delegates to the
     * shared shore/developer check in App\Support\VesselScope rather than a
     * local literal, so a developer account passes these admin gates too.
     */
    private function isAdmin(?User $user): bool
    {
        return VesselScope::isShore($user);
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

        // Only allow self or admin. This used to test a non-existent is_admin
        // column, which always read null -- i.e. it denied every admin too.
        if ($request->user()->id !== $user->id && ! $this->isAdmin($request->user())) {
            return response()->json([
                'success' => false,
                'message' => 'This action is unauthorized.',
            ], 403);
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

        // Check if authenticated user is admin. Same dead is_admin check as
        // viewUser: it denied everybody, admins included.
        if (! $this->isAdmin($request->user())) {
            return response()->json([
                'success' => false,
                'message' => 'This action is unauthorized. Admin access required.',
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

        // is_admin is not a column. Writing to it threw a "column does not
        // exist" QueryException on save, so passing the flag at all turned this
        // endpoint into a 500. Translate it onto the column that does exist.
        if ($request->has('is_admin') && $request->input('is_admin') !== null) {
            $user->role = $request->boolean('is_admin') ? 'admin' : 'user';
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
        $token = $request->user()->currentAccessToken();

        // Only a real bearer token can be revoked. A session-authenticated
        // sanctum request yields a TransientToken, which has no delete().
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Logged out successfully'
        ], 200);
    }
}
