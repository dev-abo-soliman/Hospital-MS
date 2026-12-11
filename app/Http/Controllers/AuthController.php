<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'max:72', 'confirmed'],
        ]);
        $user = User::create($data)->refresh();
        return ApiResponse::success(
            $user->only(['id', 'name', 'email', 'role']),
            'ACCOUNT CREATED',
            201
        );
    }
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);
        $User = User::where('email', $credentials['email'])->first();
        if (!$User || !Hash::check($credentials['password'], $User->password)) {
            return ApiResponse::error('Invalid credentials', 'INVALID_CREDENTIALS', 401);

        }
        if (!$User->is_active) {
            return ApiResponse::error('Account is disabled', 'ACCOUNT_DISABLED', 403);
        }
        $tokenRequest = Request::create('/oauth/token', 'POST', [
            'grant_type' => 'password',
            'client_id' => config('services.passport.client_id'),
            'client_secret' => config('services.passport.client_secret'),
            'username' => $User->email,
            'password' => $credentials['password'],
            'scope' => $User->role,
        ]);
        $tokenRequest->server->set('REMOTE_ADDR', $request->ip());

        app()->instance('request', $tokenRequest);

        try {
            $response = Route::dispatch($tokenRequest);
        } finally {
            app()->instance('request', $request);
        }

        if ($response->getStatusCode() !== 200) {
            Log::error('Passport token request failed', ['status' => $response->getStatusCode()]);
            return ApiResponse::error('Could not issue token', 'TOKEN_ERROR', 500);
        }

        $tokens = json_decode($response->getContent(), true);

        return ApiResponse::success([
            'token_type' => $tokens['token_type'],
            'expires_in' => $tokens['expires_in'],
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'],
            'user' => $User->only(['id', 'name', 'email', 'role']),
        ], 'Login successful');
    }
    public function refresh(Request $request): JsonResponse
    {
        $data = $request->validate([
            'refresh_token' => ['required', 'string'],
        ]);

        $tokenRequest = Request::create('/oauth/token', 'POST', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $data['refresh_token'],
            'client_id' => config('services.passport.client_id'),
            'client_secret' => config('services.passport.client_secret'),
        ]);
        $tokenRequest->server->set('REMOTE_ADDR', $request->ip());

        app()->instance('request', $tokenRequest);

        try {
            $response = Route::dispatch($tokenRequest);
        } finally {
            app()->instance('request', $request);
        }
        if ($response->getStatusCode() !== 200) {
            Log::warning('Refresh token request failed', [
                'status' => $response->getStatusCode(),
            ]);

            return ApiResponse::error('Invalid refresh token', 'INVALID_REFRESH_TOKEN', 401);
        }
        $tokens = json_decode($response->getContent(), true);

        return ApiResponse::success([
            'token_type' => $tokens['token_type'],
            'expires_in' => $tokens['expires_in'],
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'],
        ], 'Token refreshed');
    }
    public function me(Request $request): JsonResponse
    {
        return ApiResponse::success(
            $request->user()->only(['id', 'name', 'email', 'role'])
        );
    }
    public function logout(Request $request): JsonResponse
    {
        $accessToken = $request->user()->currentAccessToken();

        $accessToken->refreshToken?->revoke();
        $accessToken->revoke();

        return ApiResponse::success(null, 'Logged out');
    }
}
