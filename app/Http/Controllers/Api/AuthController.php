<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Requests\Auth\LoginRequest;
use App\Http\Resources\UserResource;
use App\Models\UserDevice;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Auth Controller (API)
 *
 * Handles API authentication endpoints for Flutter application.
 * Thin controller: delegates all logic to AuthService.
 */
class AuthController extends ApiController
{
    public function __construct(
        private readonly AuthService $authService,
    ) {}

    /**
     * POST /api/v1/auth/login
     * Authenticate a user and return a Sanctum token.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $result = $this->authService->login(
            email: $request->validated('email'),
            password: $request->validated('password'),
            deviceName: $request->validated('device_name', 'flutter-app'),
        );

        return $this->success([
            'token'      => $result['token'],
            'token_type' => 'Bearer',
            'user'       => new UserResource($result['user']),
        ], 'Login successful.');
    }

    /**
     * POST /api/v1/auth/logout
     * Revoke the current access token and optionally deactivate the device push_id.
     */
    public function logout(Request $request): JsonResponse
    {
        $pushId = $request->input('push_id');
        if (is_string($pushId) && trim($pushId) !== '') {
            UserDevice::where('push_id', trim($pushId))
                ->where('user_id', (string) $request->user()->id)
                ->update(['is_active' => false]);
        }

        $this->authService->logout($request->user());

        return $this->success(message: 'Logged out successfully.');
    }

    /**
     * GET /api/v1/auth/me
     * Return the authenticated user's profile.
     */
    public function me(Request $request): JsonResponse
    {
        $user = $this->authService->me($request->user());

        return $this->success(new UserResource($user));
    }
}
