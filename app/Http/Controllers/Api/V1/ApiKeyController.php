<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreApiKeyRequest;
use App\Http\Resources\Api\V1\ApiKeyResource;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\ApiKeyGenerator;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ApiKeyController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $this->authenticatedUser($request);

        return ApiKeyResource::collection(
            $user->apiKeys()->orderBy('id')->get(),
        );
    }

    public function store(StoreApiKeyRequest $request, ApiKeyGenerator $generator): JsonResponse
    {
        $validated = $request->validated();
        $user = $this->authenticatedUser($request);

        return DB::transaction(function () use ($request, $user, $validated, $generator): JsonResponse {
            $lockedUser = User::query()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedUser->activeApiKeys()->count() >= ApiKey::MAX_ACTIVE_PER_USER) {
                throw ValidationException::withMessages([
                    'name' => sprintf('You may have at most %d active API keys.', ApiKey::MAX_ACTIVE_PER_USER),
                ]);
            }

            [$apiKey, $plain] = $this->issueKey(
                $lockedUser,
                $validated['name'],
                $validated['environment'],
                $validated['abilities'],
                $generator,
            );

            return $this->createdResponse($request, $apiKey, $plain);
        });
    }

    public function revoke(Request $request, int $id): ApiKeyResource
    {
        $apiKey = $this->ownedApiKey($request, $id);

        if ($apiKey->revoked_at === null) {
            $apiKey->revoked_at = now();
            $apiKey->save();
        }

        return new ApiKeyResource($apiKey);
    }

    public function roll(Request $request, int $id, ApiKeyGenerator $generator): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        return DB::transaction(function () use ($request, $user, $id, $generator): JsonResponse {
            $apiKey = $user->apiKeys()
                ->whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $apiKey->isUsable()) {
                throw new ConflictHttpException('An expired or revoked API key cannot be rolled.');
            }

            $graceExpiry = now()->addHours(24);

            if ($apiKey->expires_at->greaterThan($graceExpiry)) {
                $apiKey->expires_at = $graceExpiry;
                $apiKey->save();
            }

            // A roll may briefly exceed the create limit to keep the old key usable during handoff.
            [$newApiKey, $plain] = $this->issueKey(
                $user,
                $apiKey->name,
                $apiKey->environment,
                $apiKey->abilities ?? [],
                $generator,
            );

            return $this->createdResponse($request, $newApiKey, $plain);
        });
    }

    /**
     * @param  array<string>  $abilities
     * @return array{0: ApiKey, 1: string}
     */
    private function issueKey(
        User $user,
        string $name,
        string $environment,
        array $abilities,
        ApiKeyGenerator $generator,
    ): array {
        $generated = $generator->generateApiKey($environment);
        $apiKey = new ApiKey;
        $apiKey->name = $name;
        $apiKey->environment = $environment;
        $apiKey->hash = $generated['key_hash'];
        $apiKey->last_four = $generated['last_four'];
        $apiKey->abilities = $abilities;
        $apiKey->expires_at = now()->addDays(30);
        $user->apiKeys()->save($apiKey);

        return [$apiKey, $generated['plain']];
    }

    private function createdResponse(Request $request, ApiKey $apiKey, string $plain): JsonResponse
    {
        $data = ApiKeyResource::make($apiKey)->resolve($request);
        $data['key'] = $plain;

        return response()->json(['data' => $data], 201)
            ->header('Cache-Control', 'no-store');
    }

    private function ownedApiKey(Request $request, int $id): ApiKey
    {
        return $this->authenticatedUser($request)
            ->apiKeys()
            ->whereKey($id)
            ->firstOrFail();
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
