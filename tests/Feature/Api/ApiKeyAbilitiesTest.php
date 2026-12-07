<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\AssertsOpenApiContract;

trait ApiKeyAbilitiesTestHelpers
{
    protected function createKeyFor(User $user, array $payload): TestResponse
    {
        return $this->withToken($user->createToken('api-key-abilities')->plainTextToken)
            ->postJson('/api/v1/api-keys', [
                'name' => 'Partner integration',
                'environment' => 'test',
                ...$payload,
            ]);
    }

    protected function sanctumTokenFor(User $user): string
    {
        return $user->createToken('api-key-abilities')->plainTextToken;
    }
}

uses(RefreshDatabase::class, AssertsOpenApiContract::class, ApiKeyAbilitiesTestHelpers::class);

test('a key without abilities defaults to nearest cities access', function (): void {
    $user = User::factory()->create();

    $response = $this->createKeyFor($user, [])
        ->assertCreated()
        ->assertJsonPath('data.abilities', ['cities:nearest']);

    $this->assertMatchesOpenApi($response);
});

test('a key with only suggestions ability is forbidden from nearest cities', function (): void {
    $user = User::factory()->create();

    $created = $this->createKeyFor($user, ['abilities' => ['suggestions:write']])
        ->assertCreated();
    $plain = $created->json('data.key');

    $response = $this->withToken($plain)
        ->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
        ->assertForbidden()
        ->assertHeader('WWW-Authenticate', 'Bearer realm="geo-api", error="insufficient_scope", scope="cities:nearest"')
        ->assertHeader('Content-Type', 'application/problem+json');

    $this->assertMatchesOpenApi($response);
});

dataset('invalid API key abilities', [
    'wildcard' => [['*']],
    'unknown ability' => [['districts:write']],
    'empty list' => [[]],
    'duplicate abilities' => [['cities:nearest', 'cities:nearest']],
    'not an array' => ['cities:nearest'],
]);

test('invalid abilities return 422 without creating a key', function (mixed $abilities): void {
    $user = User::factory()->create();

    $response = $this->withToken($this->sanctumTokenFor($user))
        ->postJson('/api/v1/api-keys', [
            'name' => 'Partner integration',
            'environment' => 'test',
            'abilities' => $abilities,
        ])
        ->assertUnprocessable();

    $this->assertSame(0, $user->apiKeys()->count());
    $this->assertMatchesOpenApi($response);
})->with('invalid API key abilities');

test('rolling a key copies its abilities', function (): void {
    $user = User::factory()->create();

    $created = $this->createKeyFor($user, ['abilities' => ['suggestions:write']])
        ->assertCreated();
    $id = $created->json('data.id');

    $response = $this->withToken($this->sanctumTokenFor($user))
        ->postJson("/api/v1/api-keys/{$id}/roll")
        ->assertCreated()
        ->assertJsonPath('data.abilities', ['suggestions:write']);

    $this->assertMatchesOpenApi($response);
});

test('the key list includes abilities', function (): void {
    $user = User::factory()->create();

    $this->createKeyFor($user, ['abilities' => ['suggestions:write']])
        ->assertCreated();

    $response = $this->withToken($this->sanctumTokenFor($user))
        ->getJson('/api/v1/api-keys')
        ->assertOk()
        ->assertJsonPath('data.0.abilities', ['suggestions:write']);

    $this->assertMatchesOpenApi($response);
});
