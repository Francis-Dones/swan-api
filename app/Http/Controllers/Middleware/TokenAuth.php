<?php
// app/Http/Middleware/TokenAuth.php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;

class TokenAuth
{
    public function handle(Request $request, Closure $next)
    {
        $token = $request->bearerToken();

        if (!$token) {
            return response()->json([
                'status' => 'error',
                'message' => 'No token provided',
                'errors' => ['token' => ['Authentication required']],
                'data' => null
            ], 401);
        }

        $user = User::where('token', $token)->first();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid token',
                'errors' => ['token' => ['Invalid or expired token']],
                'data' => null
            ], 401);
        }

        // Add user to request for later use
        $request->merge(['auth_user' => $user]);
        
        return $next($request);
    }
}