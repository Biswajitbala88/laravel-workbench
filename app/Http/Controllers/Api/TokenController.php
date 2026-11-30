<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\CreateTokenRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Scoped personal access tokens (e.g. a read-only token for a reporting script).
 * Routes require the non-grantable "tokens:manage" ability, so only a full
 * login token can reach them.
 */
class TokenController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $currentId = $request->user()->currentAccessToken()?->getKey();

        $tokens = $request->user()->tokens()
            ->latest('id')
            ->get(['id', 'name', 'abilities', 'last_used_at', 'expires_at', 'created_at'])
            ->map(fn (PersonalAccessToken $token) => $this->present($token) + [
                'current' => $token->getKey() === $currentId,
            ]);

        return response()->json(['data' => $tokens]);
    }

    public function store(CreateTokenRequest $request): JsonResponse
    {
        $days = (int) $request->validated('expires_in_days', 30);

        $token = $request->user()->createToken(
            $request->validated('name'),
            $request->validated('abilities'),
            now()->addDays($days),
        );

        return response()->json([
            'message' => 'Token created. Store it now: it will not be shown again.',
            'data' => $this->present($token->accessToken) + [
                'token' => $token->plainTextToken,
                'token_type' => 'Bearer',
            ],
        ], 201);
    }

    public function destroy(Request $request, int $token): JsonResponse
    {
        // Scoped to the user: someone else's token id is a 404.
        $request->user()->tokens()->whereKey($token)->firstOrFail()->delete();

        return response()->json(['message' => 'Token revoked.']);
    }

    /**
     * @return array{id: int, name: string, abilities: array<int, string>, last_used_at: mixed, expires_at: string|null, created_at: mixed}
     */
    private function present(PersonalAccessToken $token): array
    {
        return [
            'id' => $token->id,
            'name' => $token->name,
            'abilities' => $token->abilities,
            'last_used_at' => $token->last_used_at,
            'expires_at' => $token->expires_at?->toIso8601String(),
            'created_at' => $token->created_at,
        ];
    }
}
