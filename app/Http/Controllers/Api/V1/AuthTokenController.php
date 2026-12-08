<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ChangePasswordRequest;
use App\Http\Requests\LoginTokenRequest;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthTokenController extends Controller
{
    public function store(LoginTokenRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = null;

        $isValid = (new Timebox)->call(
            function () use ($validated, &$user): bool {
                $user = User::query()
                    ->whereRaw('LOWER(email) = ?', [$validated['email']])
                    ->first();

                return $user !== null && Hash::check($validated['password'], $user->password);
            },
            microseconds: (int) config('auth.login_timebox_duration'),
        );

        if (! $isValid) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        $expiresAt = now()->addDays(30);
        $token = $user->createToken($validated['device_name'], ['api-keys:manage'], $expiresAt);

        return response()->json([
            'data' => [
                'token' => $token->plainTextToken,
                'expires_at' => $token->accessToken->expires_at->toISOString(),
            ],
        ], Response::HTTP_CREATED)->header('Cache-Control', 'no-store');
    }

    public function destroyCurrent(Request $request): Response
    {
        $user = $this->authenticatedUser($request);
        $token = $user->currentAccessToken();

        if (! $token instanceof PersonalAccessToken) {
            throw new AuthenticationException;
        }

        $token->delete();

        return response()->noContent();
    }

    public function destroyAll(Request $request): Response
    {
        $this->authenticatedUser($request)->tokens()->delete();

        return response()->noContent();
    }

    public function updatePassword(ChangePasswordRequest $request): Response
    {
        $user = $this->authenticatedUser($request);
        $currentToken = $user->currentAccessToken();

        if (! $currentToken instanceof PersonalAccessToken) {
            throw new AuthenticationException;
        }

        DB::transaction(function () use ($request, $user, $currentToken): void {
            $user->forceFill([
                'password' => $request->validated('password'),
            ])->save();

            $user->tokens()
                ->whereKeyNot($currentToken->getKey())
                ->delete();
        });

        return response()->noContent();
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        return $user;
    }
}
