<?php

use App\Models\ApiKey;
use App\Models\User;
use App\Services\ApiKeyGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Feature\Api\AssertsOpenApiContract;

uses(RefreshDatabase::class, AssertsOpenApiContract::class);

beforeEach(function (): void {
    config()->set('auth.login_timebox_duration', 1);
});

function createNearestApiKeyFor(User $user): string
{
    $plain = 'geo_test_'.Str::random(ApiKeyGenerator::SECRET_LENGTH);

    ApiKey::factory()->for($user)->create([
        'hash' => hash('sha256', $plain),
        'environment' => 'test',
        'last_four' => substr($plain, -4),
        'abilities' => ['cities:nearest'],
    ]);

    return $plain;
}

test('a valid login issues a named expiring management token without caching', function (): void {
    $this->freezeTime();
    $user = User::factory()->create(['email' => 'Partner@Example.com']);

    $response = $this->postJson('/api/v1/auth/tokens', [
        'email' => 'PARTNER@EXAMPLE.COM',
        'password' => 'password',
        'device_name' => 'Partner laptop',
    ])->assertCreated();
    $this->assertMatchesOpenApi($response);

    $response->assertJsonStructure(['data' => ['token', 'expires_at']]);
    $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

    $token = PersonalAccessToken::query()->sole();
    $this->assertSame('Partner laptop', $token->name);
    $this->assertSame(['api-keys:manage'], $token->abilities);
    $this->assertSame(now()->addDays(30)->timestamp, $token->expires_at->timestamp);
    $this->assertSame($token->expires_at->timestamp, strtotime($response->json('data.expires_at')));

    $this->withToken($response->json('data.token'))
        ->getJson('/api/v1/api-keys')
        ->assertOk();
});

test('unknown emails and wrong passwords return identical 422 problem responses', function (): void {
    User::factory()->create(['email' => 'partner@example.com']);

    $unknownEmail = $this->postJson('/api/v1/auth/tokens', [
        'email' => 'missing@example.com',
        'password' => 'wrong-password',
        'device_name' => 'Partner laptop',
    ])->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/problem+json');
    $this->assertMatchesOpenApi($unknownEmail);

    $wrongPassword = $this->postJson('/api/v1/auth/tokens', [
        'email' => 'partner@example.com',
        'password' => 'wrong-password',
        'device_name' => 'Partner laptop',
    ])->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/problem+json');
    $this->assertMatchesOpenApi($wrongPassword);

    $this->assertSame($unknownEmail->getContent(), $wrongPassword->getContent());
});

test('the sixth failed login attempt for one email returns 429 with retry after', function (): void {
    config(['geo.rate_limits.login_failures_per_email_per_hour' => 5]);

    foreach (range(1, 5) as $attempt) {
        $this->postJson('/api/v1/auth/tokens', [
            'email' => $attempt % 2 === 0 ? 'PARTNER@example.com' : 'partner@example.com',
            'password' => 'wrong-password',
            'device_name' => 'Partner laptop',
        ])->assertUnprocessable();
    }

    $response = $this->postJson('/api/v1/auth/tokens', [
        'email' => 'PARTNER@example.com',
        'password' => 'wrong-password',
        'device_name' => 'Partner laptop',
    ])->assertStatus(429)
        ->assertHeader('Content-Type', 'application/problem+json');
    $this->assertMatchesOpenApi($response);

    $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
});

test('the email and ip login throttle still counts successful requests', function (): void {
    User::factory()->create(['email' => 'trusted@example.com']);
    $payload = [
        'email' => 'trusted@example.com',
        'password' => 'password',
        'device_name' => 'Trusted client',
    ];

    foreach (range(1, 5) as $attempt) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.90'])
            ->postJson('/api/v1/auth/tokens', $payload)
            ->assertCreated();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.90'])
        ->postJson('/api/v1/auth/tokens', $payload)
        ->assertTooManyRequests()
        ->assertHeader('Retry-After');
});

test('email failure limits span ips but a trusted source can clear them', function (): void {
    config([
        'geo.rate_limits.login_failures_per_email_per_hour' => 2,
        'geo.rate_limits.login_trusted_source_days' => 30,
    ]);
    User::factory()->create(['email' => 'alice@example.com']);

    $payload = [
        'email' => 'alice@example.com',
        'device_name' => 'Alice laptop',
    ];

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->postJson('/api/v1/auth/tokens', $payload + ['password' => 'password'])
        ->assertCreated();

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.1'])
        ->postJson('/api/v1/auth/tokens', $payload + ['password' => 'wrong'])
        ->assertUnprocessable();
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.2'])
        ->postJson('/api/v1/auth/tokens', $payload + ['password' => 'wrong'])
        ->assertUnprocessable();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->postJson('/api/v1/auth/tokens', $payload + ['password' => 'wrong'])
        ->assertUnprocessable();
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.3'])
        ->postJson('/api/v1/auth/tokens', $payload + ['password' => 'password'])
        ->assertTooManyRequests();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->postJson('/api/v1/auth/tokens', $payload + ['password' => 'password'])
        ->assertCreated();
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.3'])
        ->postJson('/api/v1/auth/tokens', $payload + ['password' => 'password'])
        ->assertCreated();
});

test('failed logins for unknown emails use the per-email hourly bucket', function (): void {
    config(['geo.rate_limits.login_failures_per_email_per_hour' => 1]);
    $payload = [
        'email' => 'unknown@example.com',
        'password' => 'wrong',
        'device_name' => 'Unknown client',
    ];

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.61'])
        ->postJson('/api/v1/auth/tokens', $payload)
        ->assertUnprocessable();

    $blocked = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.62'])
        ->postJson('/api/v1/auth/tokens', $payload)
        ->assertTooManyRequests()
        ->assertHeader('Retry-After');

    $this->assertGreaterThan(60, (int) $blocked->headers->get('Retry-After'));
});

test('the twenty first login attempt from one ip returns 429 across different emails', function (): void {
    foreach (range(1, 20) as $attempt) {
        $response = $this->postJson('/api/v1/auth/tokens', [
            'email' => "partner{$attempt}@example.com",
            'password' => 'wrong-password',
            'device_name' => 'Partner laptop',
        ])->assertUnprocessable();
    }

    $response = $this->postJson('/api/v1/auth/tokens', [
        'email' => 'partner21@example.com',
        'password' => 'wrong-password',
        'device_name' => 'Partner laptop',
    ])->assertStatus(429)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader('Retry-After');
    $this->assertMatchesOpenApi($response);
});

test('unauthenticated requests to session lifecycle endpoints return 401 problem responses', function (
    string $method,
    string $url,
    array $payload,
): void {
    $response = $this->json($method, $url, $payload)
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/problem+json');

    $this->assertMatchesOpenApi($response);
})->with([
    'logout current token' => ['DELETE', '/api/v1/auth/tokens/current', []],
    'logout all tokens' => ['DELETE', '/api/v1/auth/tokens', []],
    'change password' => ['PUT', '/api/v1/auth/password', []],
]);

test('logging out deletes only the current token', function (): void {
    $user = User::factory()->create();
    $currentToken = $user->createToken('current device', ['api-keys:manage']);
    $otherToken = $user->createToken('other device', ['api-keys:manage']);

    $logout = $this->withToken($currentToken->plainTextToken)
        ->deleteJson('/api/v1/auth/tokens/current')
        ->assertNoContent();
    $this->assertMatchesOpenApi($logout);

    $this->app['auth']->forgetGuards();

    $this->withToken($currentToken->plainTextToken)
        ->getJson('/api/v1/api-keys')
        ->assertUnauthorized();

    $this->app['auth']->forgetGuards();

    $this->withToken($otherToken->plainTextToken)
        ->getJson('/api/v1/api-keys')
        ->assertOk();
});

test('logging out everywhere invalidates session tokens but leaves partner api keys usable', function (): void {
    $user = User::factory()->create();
    $currentToken = $user->createToken('current device', ['api-keys:manage']);
    $otherToken = $user->createToken('other device', ['api-keys:manage']);
    $apiKey = createNearestApiKeyFor($user);

    $logout = $this->withToken($currentToken->plainTextToken)
        ->deleteJson('/api/v1/auth/tokens')
        ->assertNoContent();
    $this->assertMatchesOpenApi($logout);

    $this->app['auth']->forgetGuards();

    $this->withToken($currentToken->plainTextToken)
        ->getJson('/api/v1/api-keys')
        ->assertUnauthorized();

    $this->app['auth']->forgetGuards();

    $this->withToken($otherToken->plainTextToken)
        ->getJson('/api/v1/api-keys')
        ->assertUnauthorized();

    $this->withToken($apiKey)
        ->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
        ->assertOk();
});

test('changing password preserves the current token and removes other tokens', function (): void {
    $user = User::factory()->create();
    $currentToken = $user->createToken('current device', ['api-keys:manage']);
    $otherToken = $user->createToken('other device', ['api-keys:manage']);
    $apiKey = createNearestApiKeyFor($user);

    $passwordChange = $this->withToken($currentToken->plainTextToken)
        ->putJson('/api/v1/auth/password', [
            'current_password' => 'password',
            'password' => 'correct horse battery staple',
            'password_confirmation' => 'correct horse battery staple',
        ])
        ->assertNoContent();
    $this->assertMatchesOpenApi($passwordChange);

    $this->assertTrue(Hash::check('correct horse battery staple', $user->fresh()->password));

    $this->app['auth']->forgetGuards();

    $this->withToken($currentToken->plainTextToken)
        ->getJson('/api/v1/api-keys')
        ->assertOk();

    $this->app['auth']->forgetGuards();

    $this->withToken($otherToken->plainTextToken)
        ->getJson('/api/v1/api-keys')
        ->assertUnauthorized();

    $this->withToken($apiKey)
        ->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
        ->assertOk();
});

test('a wrong current password returns 422 without changing the password or invalidating tokens', function (): void {
    $user = User::factory()->create();
    $token = $user->createToken('current device', ['api-keys:manage']);

    $response = $this->withToken($token->plainTextToken)
        ->putJson('/api/v1/auth/password', [
            'current_password' => 'incorrect',
            'password' => 'correct horse battery staple',
            'password_confirmation' => 'correct horse battery staple',
        ])
        ->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/problem+json');
    $this->assertMatchesOpenApi($response);

    $this->assertTrue(Hash::check('password', $user->fresh()->password));

    $this->withToken($token->plainTextToken)
        ->getJson('/api/v1/api-keys')
        ->assertOk();
});

test('password changes require the current password', function (): void {
    $user = User::factory()->create();
    $token = $user->createToken('current device', ['api-keys:manage']);

    $this->withToken($token->plainTextToken)
        ->putJson('/api/v1/auth/password', [
            'password' => 'correct horse battery staple',
            'password_confirmation' => 'correct horse battery staple',
        ])
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['current_password']]);
});

dataset('invalid new passwords', [
    'too short' => ['short', 'short'],
    'confirmation mismatch' => ['correct horse battery staple', 'different password'],
]);

test('password changes reject short or unconfirmed passwords', function (
    string $password,
    string $confirmation,
): void {
    $user = User::factory()->create();
    $token = $user->createToken('current device', ['api-keys:manage']);

    $this->withToken($token->plainTextToken)
        ->putJson('/api/v1/auth/password', [
            'current_password' => 'password',
            'password' => $password,
            'password_confirmation' => $confirmation,
        ])
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['password']]);
})->with('invalid new passwords');

test('management endpoints reject session tokens without the management ability', function (): void {
    $user = User::factory()->create();
    $token = $user->createToken('nearest only', ['cities:nearest']);

    $response = $this->withToken($token->plainTextToken)
        ->getJson('/api/v1/api-keys')
        ->assertForbidden()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader(
            'WWW-Authenticate',
            'Bearer realm="geo-api", error="insufficient_scope", scope="api-keys:manage"',
        );
    $this->assertMatchesOpenApi($response);
});

test('a session token expires after thirty one days', function (): void {
    $this->freezeTime();
    $user = User::factory()->create();

    $login = $this->postJson('/api/v1/auth/tokens', [
        'email' => $user->email,
        'password' => 'password',
        'device_name' => 'Partner laptop',
    ])->assertCreated();

    $this->travel(31)->days();

    $this->withToken($login->json('data.token'))
        ->getJson('/api/v1/api-keys')
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/problem+json');
});
