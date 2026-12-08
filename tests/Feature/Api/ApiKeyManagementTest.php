<?php

use App\Models\ApiKey;
use App\Models\User;
use App\Services\ApiKeyGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Api\AssertsOpenApiContract;

trait ApiKeyManagementTestHelpers
{
    /**
     * @return array{apiKey: ApiKey, plain: string}
     */
    protected function createApiKeyFor(User $user, array $attributes = []): array
    {
        $plain = 'geo_test_'.Str::random(ApiKeyGenerator::SECRET_LENGTH);

        $apiKey = ApiKey::factory()->for($user)->create(array_merge([
            'environment' => 'test',
            'hash' => hash('sha256', $plain),
            'last_four' => substr($plain, -4),
        ], $attributes));

        return [
            'apiKey' => $apiKey,
            'plain' => $plain,
        ];
    }

    protected function sanctumTokenFor(User $user): string
    {
        return $user->createToken('api-key-management')->plainTextToken;
    }
}

uses(RefreshDatabase::class, AssertsOpenApiContract::class, ApiKeyManagementTestHelpers::class);

dataset('api key management endpoints', [
    'list' => ['GET', '/api/v1/api-keys', []],
    'create' => ['POST', '/api/v1/api-keys', ['name' => 'Partner', 'environment' => 'test']],
    'revoke' => ['POST', '/api/v1/api-keys/1/revoke', []],
    'roll' => ['POST', '/api/v1/api-keys/1/roll', []],
]);

test('guests receive 401 problem responses from API key management endpoints', function (
    string $method,
    string $url,
    array $payload,
): void {
    $response = $this->json($method, $url, $payload)
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader('WWW-Authenticate', 'Bearer');

    $this->assertMatchesOpenApi($response);
})->with('api key management endpoints');

test('creating a key returns it once without caching and the key authenticates nearest cities', function (): void {
    $user = User::factory()->create();

    $response = $this->withToken($this->sanctumTokenFor($user))
        ->postJson('/api/v1/api-keys', [
            'name' => 'Partner integration',
            'environment' => 'test',
        ])
        ->assertCreated();

    $cacheControl = $response->headers->get('Cache-Control');
    $this->assertIsString($cacheControl);
    $this->assertStringContainsString('no-store', $cacheControl);

    $this->assertMatchesOpenApi($response);

    $plain = $response->json('data.key');
    $this->assertIsString($plain);

    $nearestResponse = $this->withToken($plain)
        ->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
        ->assertOk();

    $this->assertMatchesOpenApi($nearestResponse);
});

test('the key list contains only the authenticated users allow-listed key metadata', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $ownKey = ApiKey::factory()->for($user)->create(['name' => 'My integration']);
    ApiKey::factory()->for($otherUser)->create(['name' => 'Other integration']);

    $response = $this->withToken($this->sanctumTokenFor($user))
        ->getJson('/api/v1/api-keys')
        ->assertOk();

    $this->assertMatchesOpenApi($response);

    $data = $response->json('data');
    $this->assertCount(1, $data);
    $this->assertSame($ownKey->getKey(), $data[0]['id']);
    $this->assertSame(
        ['id', 'name', 'environment', 'last_four', 'expires_at', 'revoked_at', 'last_used_at', 'abilities'],
        array_keys($data[0]),
    );
});

test('revoking an owned key makes it unusable on nearest cities', function (): void {
    $user = User::factory()->create();
    ['apiKey' => $apiKey, 'plain' => $plain] = $this->createApiKeyFor($user);

    $response = $this->withToken($this->sanctumTokenFor($user))
        ->postJson("/api/v1/api-keys/{$apiKey->getKey()}/revoke")
        ->assertOk();

    $this->assertNotNull($response->json('data.revoked_at'));
    $this->assertMatchesOpenApi($response);

    $nearestResponse = $this->withToken($plain)
        ->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
        ->assertUnauthorized();

    $this->assertMatchesOpenApi($nearestResponse);
});

test('a user receives 404 when revoking another users key', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $otherKey = ApiKey::factory()->for($otherUser)->create();

    $response = $this->withToken($this->sanctumTokenFor($user))
        ->postJson("/api/v1/api-keys/{$otherKey->getKey()}/revoke")
        ->assertNotFound();

    $this->assertNull($otherKey->fresh()->revoked_at);
    $this->assertMatchesOpenApi($response);
});

test('revoking the same key twice preserves its original revoked timestamp', function (): void {
    $user = User::factory()->create();
    $apiKey = ApiKey::factory()->for($user)->create();
    $url = "/api/v1/api-keys/{$apiKey->getKey()}/revoke";

    $this->freezeTime();

    $firstResponse = $this->withToken($this->sanctumTokenFor($user))
        ->postJson($url)
        ->assertOk();

    $this->assertMatchesOpenApi($firstResponse);
    $revokedAt = $firstResponse->json('data.revoked_at');

    $this->travel(1)->minute();

    $secondResponse = $this->postJson($url)->assertOk();

    $this->assertSame($revokedAt, $secondResponse->json('data.revoked_at'));
    $this->assertMatchesOpenApi($secondResponse);
});

test('rolling a key returns a working replacement and expires the old key after 24 hours', function (): void {
    $user = User::factory()->create();
    ['apiKey' => $apiKey, 'plain' => $oldPlain] = $this->createApiKeyFor($user);

    $this->freezeTime();

    $response = $this->withToken($this->sanctumTokenFor($user))
        ->postJson("/api/v1/api-keys/{$apiKey->getKey()}/roll")
        ->assertCreated();

    $cacheControl = $response->headers->get('Cache-Control');
    $this->assertIsString($cacheControl);
    $this->assertStringContainsString('no-store', $cacheControl);

    $this->assertMatchesOpenApi($response);

    $newPlain = $response->json('data.key');
    $this->assertIsString($newPlain);

    $this->withToken($newPlain)
        ->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
        ->assertOk();

    $this->withToken($oldPlain)
        ->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
        ->assertOk();

    $this->travel(25)->hours();

    $oldKeyResponse = $this->withToken($oldPlain)
        ->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
        ->assertUnauthorized();

    $this->assertMatchesOpenApi($oldKeyResponse);
});

test('rolling a revoked key returns 409', function (): void {
    $user = User::factory()->create();
    $apiKey = ApiKey::factory()->for($user)->revoked()->create();

    $response = $this->withToken($this->sanctumTokenFor($user))
        ->postJson("/api/v1/api-keys/{$apiKey->getKey()}/roll")
        ->assertStatus(409);

    $this->assertMatchesOpenApi($response);
});

test('rolling an expired key returns 409 without extending its expiry', function (): void {
    $user = User::factory()->create();

    $this->freezeTime();

    $expiresAt = now()->subDay();
    $apiKey = ApiKey::factory()->for($user)->create(['expires_at' => $expiresAt]);

    $response = $this->withToken($this->sanctumTokenFor($user))
        ->postJson("/api/v1/api-keys/{$apiKey->getKey()}/roll")
        ->assertStatus(409);

    $this->assertSame(
        $expiresAt->toDateTimeString(),
        $apiKey->fresh()->expires_at->toDateTimeString(),
    );
    $this->assertSame(1, $user->apiKeys()->count());
    $this->assertMatchesOpenApi($response);
});

test('rolling a key that expires within 24 hours preserves its earlier expiry', function (): void {
    $user = User::factory()->create();

    $this->freezeTime();

    $expiresAt = now()->addHours(2);
    ['apiKey' => $apiKey, 'plain' => $plain] = $this->createApiKeyFor($user, [
        'expires_at' => $expiresAt,
    ]);

    $response = $this->withToken($this->sanctumTokenFor($user))
        ->postJson("/api/v1/api-keys/{$apiKey->getKey()}/roll")
        ->assertCreated();

    $this->assertSame(
        $expiresAt->toDateTimeString(),
        $apiKey->fresh()->expires_at->toDateTimeString(),
    );
    $this->assertMatchesOpenApi($response);

    $this->travel(3)->hours();

    $nearestResponse = $this->withToken($plain)
        ->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
        ->assertUnauthorized();

    $this->assertMatchesOpenApi($nearestResponse);
});

test('rolling at the active key limit allows one temporary key during handoff', function (): void {
    $user = User::factory()->create();

    $this->freezeTime();

    ['apiKey' => $apiKey] = $this->createApiKeyFor($user);
    ApiKey::factory()->count(9)->for($user)->create();

    $response = $this->withToken($this->sanctumTokenFor($user))
        ->postJson("/api/v1/api-keys/{$apiKey->getKey()}/roll")
        ->assertCreated();

    $this->assertSame(11, $user->activeApiKeys()->count());
    $this->assertMatchesOpenApi($response);

    $this->travel(25)->hours();

    $this->assertSame(10, $user->activeApiKeys()->count());
});

dataset('invalid API key payloads', [
    'missing name' => [['environment' => 'test']],
    'name exceeds 100 characters' => [['name' => str_repeat('x', 101), 'environment' => 'test']],
    'unsupported environment' => [['name' => 'Partner', 'environment' => 'staging']],
    'missing environment' => [['name' => 'Partner']],
]);

test('invalid API key payloads return 422', function (array $payload): void {
    $user = User::factory()->create();

    $response = $this->withToken($this->sanctumTokenFor($user))
        ->postJson('/api/v1/api-keys', $payload)
        ->assertUnprocessable();

    $this->assertMatchesOpenApi($response);
})->with('invalid API key payloads');

test('creating an eleventh active key returns 422', function (): void {
    $user = User::factory()->create();
    ApiKey::factory()->count(10)->for($user)->create();

    $response = $this->withToken($this->sanctumTokenFor($user))
        ->postJson('/api/v1/api-keys', [
            'name' => 'Eleventh integration',
            'environment' => 'test',
        ])
        ->assertUnprocessable();

    $this->assertSame(10, $user->apiKeys()->count());
    $this->assertMatchesOpenApi($response);
});

test('revoked and expired keys do not count toward the active key limit', function (): void {
    $user = User::factory()->create();
    ApiKey::factory()->count(9)->for($user)->create();
    ApiKey::factory()->for($user)->revoked()->create();
    ApiKey::factory()->for($user)->expired()->create();

    $response = $this->withToken($this->sanctumTokenFor($user))
        ->postJson('/api/v1/api-keys', [
            'name' => 'Active integration',
            'environment' => 'test',
        ])
        ->assertCreated();

    $this->assertMatchesOpenApi($response);
});
