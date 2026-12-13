<?php

use App\Models\ApiKey;
use App\Models\User;
use Database\Seeders\GeoDataSeeder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

test('api key rate limit returns 429 with Retry-After after the configured limit', function (): void {
    config(['geo.plans.free' => ['per_minute' => 2, 'per_day' => 100]]);

    $this->withApiKey();
    $url = '/api/v1/cities/nearest?lat=6.9&lng=79.8';

    $this->getJson($url)->assertOk();
    $this->getJson($url)->assertOk();
    $this->getJson($url)
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertHeader('Content-Type', 'application/problem+json');
});

test('two api keys belonging to one user share a rate limit bucket', function (): void {
    config(['geo.plans.free' => ['per_minute' => 2, 'per_day' => 100]]);

    $url = '/api/v1/cities/nearest?lat=6.9&lng=79.8';
    $partner = User::factory()->free()->create();
    $this->withApiKey(fn (Factory $factory): Factory => $factory->for($partner));

    $this->getJson($url)->assertOk();

    $this->withApiKey(fn (Factory $factory): Factory => $factory->for($partner))
        ->getJson($url)
        ->assertOk();

    $this->getJson($url)->assertTooManyRequests();
});

test('a pro user gets more requests per minute than a free user', function (): void {
    config([
        'geo.plans.free' => ['per_minute' => 1, 'per_day' => 100],
        'geo.plans.pro' => ['per_minute' => 2, 'per_day' => 100],
    ]);

    $url = '/api/v1/cities/nearest?lat=6.9&lng=79.8';
    $freeUser = User::factory()->free()->create();
    $proUser = User::factory()->pro()->create();

    $this->withApiKey(fn (Factory $factory): Factory => $factory->for($freeUser))
        ->getJson($url)
        ->assertOk();
    $this->getJson($url)->assertTooManyRequests();

    $this->withApiKey(fn (Factory $factory): Factory => $factory->for($proUser))
        ->getJson($url)
        ->assertOk();
    $this->getJson($url)->assertOk();
    $this->getJson($url)->assertTooManyRequests();
});

test('nearest cities responses include the remaining api key requests', function (): void {
    config(['geo.plans.free' => ['per_minute' => 3, 'per_day' => 100]]);

    $this->withApiKey()
        ->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
        ->assertOk()
        ->assertHeader('X-RateLimit-Remaining', '2');
});

test('api key limiter rejects a request without the api key attribute', function (): void {
    $limiter = RateLimiter::limiter('api-key');

    expect($limiter)->not->toBeNull()
        ->and(fn (): array => $limiter(Request::create('/api/v1/cities/nearest')))
        ->toThrow(LogicException::class, 'The api-key rate limiter requires the api_key request attribute.');
});

test('api key limiter throws when the plan rate limits are missing', function (): void {
    config(['geo.plans.free' => null]);
    $apiKey = ApiKey::factory()->for(User::factory()->free()->create())->create();
    $request = Request::create('/api/v1/cities/nearest');
    $request->attributes->set('api_key', $apiKey);
    $limiter = RateLimiter::limiter('api-key');

    expect($limiter)->not->toBeNull()
        ->and(fn (): array => $limiter($request))
        ->toThrow(LogicException::class, 'Rate limits are not configured for the [free] plan.');
});

test('city searches have a tighter per ip limit than plain reads', function (): void {
    config([
        'geo.rate_limits.public_per_minute' => 100,
        'geo.rate_limits.search_per_minute' => 2,
    ]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.31']);

    $this->getJson('/api/v1/cities?q=')->assertOk();
    $this->getJson('/api/v1/cities?q=Col')->assertOk();
    $this->getJson('/api/v1/cities?q=Kan')->assertOk();
    $this->getJson('/api/v1/cities?q=Gal')
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertHeader('Content-Type', 'application/problem+json');

    $this->getJson('/api/v1/cities')->assertOk();
});

test('cursor pages have a daily per ip budget without blocking first pages', function (): void {
    config([
        'geo.rate_limits.public_per_minute' => 100,
        'geo.rate_limits.cursor_pages_per_day' => 1,
    ]);
    $this->seed(GeoDataSeeder::class);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.32']);

    $cursor = $this->getJson('/api/v1/cities?limit=1')
        ->assertOk()
        ->json('next_cursor');
    $this->assertNotEmpty($cursor);

    $nextCursor = $this->getJson('/api/v1/cities?limit=1&cursor='.urlencode($cursor))
        ->assertOk()
        ->json('next_cursor');

    $blocked = $this->getJson('/api/v1/cities?limit=1&cursor='.urlencode($nextCursor ?? $cursor))
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertHeader('Content-Type', 'application/problem+json');

    $this->assertGreaterThan(60, (int) $blocked->headers->get('Retry-After'));
    $this->getJson('/api/v1/cities?limit=1')->assertOk();
});

test('public read requests from one ip are rate limited', function (): void {
    config(['geo.rate_limits.public_per_minute' => 2]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10']);

    $this->getJson('/api/v1/provinces')->assertOk();
    $this->getJson('/api/v1/provinces')->assertOk();
    $this->getJson('/api/v1/provinces')
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertHeader('Content-Type', 'application/problem+json');
});
