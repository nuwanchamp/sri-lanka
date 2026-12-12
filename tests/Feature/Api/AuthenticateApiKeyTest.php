<?php

use App\Http\Middleware\AuthenticateApiKey;
use App\Models\ApiKey;
use App\Services\ApiKeyGenerator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Route::get('/api/testing/protected', function (Request $request): JsonResponse {
        $apiKey = $request->attributes->get('api_key');

        return response()->json(['api_key_id' => $apiKey->getKey()]);
    })->middleware(AuthenticateApiKey::class);
});

test('rejects the basic authentication scheme', function (): void {
    $this->withHeader('Authorization', 'Basic '.base64_encode('user:password'))
        ->getJson('/api/testing/protected')
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer realm="geo-api"')
        ->assertHeader('Content-Type', 'application/problem+json');
});

test('rejects tokens without the geo prefix before querying the database', function (): void {
    $apiKeyQueries = 0;
    DB::listen(function (QueryExecuted $query) use (&$apiKeyQueries): void {
        if (str_contains($query->sql, 'api_keys')) {
            $apiKeyQueries++;
        }
    });

    $this->withHeader('Authorization', 'Bearer not-a-geo-key')
        ->getJson('/api/testing/protected')
        ->assertUnauthorized()
        ->assertJsonPath('detail', "This doesn't look like a Geo API key. Check that you copied all of it.");

    $this->assertSame(0, $apiKeyQueries);
});

test('rejects an unknown geo key with a specific detail', function (): void {
    $this->withHeader('Authorization', 'Bearer '.apiKeyTestToken())
        ->getJson('/api/testing/protected')
        ->assertUnauthorized()
        ->assertJsonPath('detail', 'Unknown API key. Check that you copied the correct key.');
});

test('locks out an ip after failed keys before looking up a valid key', function (): void {
    config(['geo.rate_limits.failed_keys_per_minute' => 1]);
    $plainToken = apiKeyTestToken();
    ApiKey::factory()->create([
        'hash' => hash('sha256', $plainToken),
        'environment' => 'test',
    ]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.91'])
        ->withHeader('Authorization', 'Bearer not-a-geo-key')
        ->getJson('/api/testing/protected')
        ->assertUnauthorized();

    $apiKeyQueries = 0;
    DB::listen(function (QueryExecuted $query) use (&$apiKeyQueries): void {
        if (str_contains($query->sql, 'api_keys')) {
            $apiKeyQueries++;
        }
    });

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson('/api/testing/protected')
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertHeader('Content-Type', 'application/problem+json');

    $this->assertSame(0, $apiKeyQueries);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.92'])
        ->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson('/api/testing/protected')
        ->assertOk();
});

test('reports revoked and expired keys separately', function (): void {
    $revokedToken = apiKeyTestToken();
    ApiKey::factory()->revoked()->create([
        'hash' => hash('sha256', $revokedToken),
        'environment' => 'test',
    ]);

    $this->withHeader('Authorization', 'Bearer '.$revokedToken)
        ->getJson('/api/testing/protected')
        ->assertUnauthorized()
        ->assertJsonPath('detail', 'This API key has been revoked. Ask an administrator for a replacement.');

    $expiredToken = apiKeyTestToken();
    ApiKey::factory()->expired()->create([
        'hash' => hash('sha256', $expiredToken),
        'environment' => 'test',
    ]);

    $this->withHeader('Authorization', 'Bearer '.$expiredToken)
        ->getJson('/api/testing/protected')
        ->assertUnauthorized()
        ->assertJsonPath('detail', 'This API key has expired. Create a new key.');
});

test('does not update last used at within a minute', function (): void {
    $plainToken = apiKeyTestToken();
    $lastUsedAt = now()->subSeconds(30);
    $apiKey = ApiKey::factory()->create([
        'hash' => hash('sha256', $plainToken),
        'environment' => 'test',
        'last_used_at' => $lastUsedAt,
    ]);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson('/api/testing/protected')
        ->assertOk();

    $this->assertSame(
        $lastUsedAt->toDateTimeString(),
        $apiKey->fresh()->last_used_at->toDateTimeString(),
    );
});

test('updates last used at for a key that has never been used', function (): void {
    $plainToken = apiKeyTestToken();
    $apiKey = ApiKey::factory()->create([
        'hash' => hash('sha256', $plainToken),
        'environment' => 'test',
        'last_used_at' => null,
    ]);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson('/api/testing/protected')
        ->assertOk();

    $this->assertNotNull($apiKey->fresh()->last_used_at);
});

test('rejects an api key in the query string', function (): void {
    $this->getJson('/api/testing/protected?api_key='.apiKeyTestToken())
        ->assertBadRequest()
        ->assertJsonPath('detail', 'Send your key in the Authorization header.');
});

test('rejects requests without a bearer token', function (): void {
    $this->getJson('/api/testing/protected')
        ->assertUnauthorized()
        ->assertJsonPath('detail', 'Missing API key. Send it as Authorization: Bearer <key>.')
        ->assertHeader('WWW-Authenticate', 'Bearer realm="geo-api"');
});

test('accepts a valid api key and exposes its id on the request', function (): void {
    $plainToken = apiKeyTestToken();
    $apiKey = ApiKey::factory()->create([
        'hash' => hash('sha256', $plainToken),
        'environment' => 'test',
    ]);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson('/api/testing/protected')
        ->assertOk()
        ->assertJsonPath('api_key_id', $apiKey->getKey());
});

function apiKeyTestToken(): string
{
    return 'geo_test_'.Str::random(ApiKeyGenerator::SECRET_LENGTH);
}
