<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(RegisterRequest $request): JsonResponse
    {
        $user = User::create($request->validated());

        return $this->tokenResponse($user, 'api', 'Registration successful.', 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        // Always run exactly one bcrypt check, against a dummy hash when the email
        // is unknown, so "no such user" and "wrong password" take the same time
        // (no timing-based account enumeration).
        $dummyHash = $this->dummyPasswordHash();
        $user = User::where('email', $request->email)->first();

        $passwordMatches = Hash::check($request->password, $user?->password ?? $dummyHash);

        if (! $user || ! $passwordMatches) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        return $this->tokenResponse($user, $request->input('device_name', 'api'), 'Login successful.');
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'data' => new UserResource($request->user()),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out successfully.']);
    }

    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $email = $request->validated('email');

        // Do the lookup, token write and email after the response is sent, so the
        // response is identical in content and timing whether or not the email
        // exists, or is inside the per-email resend window.
        dispatch(function () use ($email) {
            Password::sendResetLink(['email' => $email]);
        })->afterResponse();

        return response()->json([
            'message' => 'If that email is registered, a password reset link has been sent.',
        ]);
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                $user->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                ])->save();

                // Revoke all existing API tokens after a password change.
                $user->tokens()->delete();

                event(new PasswordReset($user));
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => [__($status)]]);
        }

        return response()->json(['message' => __($status)]);
    }

    /**
     * A bcrypt hash of a random string, made with the current cost settings and
     * cached, so comparing against it costs the same as a real password check.
     */
    private function dummyPasswordHash(): string
    {
        $key = 'auth:dummy-hash:'.md5(serialize(config('hashing')));

        return Cache::rememberForever($key, fn () => Hash::make(Str::random(40)));
    }

    private function tokenResponse(User $user, string $deviceName, string $message, int $status = 200): JsonResponse
    {
        $minutes = config('sanctum.expiration');
        $expiresAt = $minutes ? now()->addMinutes((int) $minutes) : null;

        $token = $user->createToken($deviceName, ['*'], $expiresAt);

        return response()->json([
            'message' => $message,
            'data' => [
                'user' => new UserResource($user),
                'token' => $token->plainTextToken,
                'token_type' => 'Bearer',
                'expires_at' => $expiresAt?->toIso8601String(),
            ],
        ], $status);
    }
}
