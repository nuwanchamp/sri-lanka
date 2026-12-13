<?php

namespace Tests\OkfEval;

use App\Models\User;
use App\Services\ApiKeyGenerator;
use Database\Seeders\GeoDataSeeder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * OKF journey — M4 kata 3 "anti-scraping" grader (API4 / API6). Written by the coach, not part of the app suite.
 * HTTP-level checks of: a per-IP failed-key throttle that runs before the key lookup,
 * a tighter per-IP limit on ?q= searches, and a per-IP daily budget for cursor pages.
 */
class M4AntiScrapingTest extends TestCase
{
    use RefreshDatabase;

    private const NEAREST = '/api/v1/cities/nearest?lat=6.9&lng=79.8';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'geo.rate_limits.public_per_minute' => 100,
            'geo.rate_limits.failed_keys_per_minute' => 3,
            'geo.rate_limits.search_per_minute' => 2,
            'geo.rate_limits.cursor_pages_per_day' => 2,
            'geo.plans.free' => ['per_minute' => 100, 'per_day' => 1000],
            'geo.plans.pro' => ['per_minute' => 100, 'per_day' => 1000],
        ]);
    }

    public function test_too_many_failed_keys_from_one_ip_get_a_429_problem_with_retry_after(): void
    {
        $this->fromIp('198.51.100.1');

        foreach (range(1, 3) as $attempt) {
            $this->withUnknownKey()->getJson(self::NEAREST)->assertUnauthorized();
        }

        $this->withUnknownKey()->getJson(self::NEAREST)
            ->assertTooManyRequests()
            ->assertHeader('Retry-After')
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('status', 429);
    }

    public function test_malformed_revoked_and_expired_keys_all_count_as_failures(): void
    {
        $this->fromIp('198.51.100.2');

        $this->withHeader('Authorization', 'Bearer not-a-geo-key')->getJson(self::NEAREST)->assertUnauthorized();
        $this->withApiKey(fn (Factory $factory): Factory => $factory->revoked())->getJson(self::NEAREST)->assertUnauthorized();
        $this->withApiKey(fn (Factory $factory): Factory => $factory->expired())->getJson(self::NEAREST)->assertUnauthorized();

        $this->withUnknownKey()->getJson(self::NEAREST)->assertTooManyRequests();
    }

    public function test_a_locked_out_ip_is_refused_before_any_api_key_lookup(): void
    {
        $this->fromIp('198.51.100.3');

        foreach (range(1, 3) as $attempt) {
            $this->withUnknownKey()->getJson(self::NEAREST)->assertUnauthorized();
        }

        $apiKeyQueries = 0;
        DB::listen(function (QueryExecuted $query) use (&$apiKeyQueries): void {
            if (str_contains($query->sql, 'api_keys')) {
                $apiKeyQueries++;
            }
        });

        $this->withUnknownKey()->getJson(self::NEAREST)->assertTooManyRequests();

        $this->assertSame(0, $apiKeyQueries, 'A locked-out IP should be refused before the api_keys table is queried.');
    }

    public function test_a_locked_out_ip_is_refused_even_with_a_valid_key(): void
    {
        $this->fromIp('198.51.100.4');

        foreach (range(1, 3) as $attempt) {
            $this->withUnknownKey()->getJson(self::NEAREST)->assertUnauthorized();
        }

        $this->withApiKey()->getJson(self::NEAREST)->assertTooManyRequests();
    }

    public function test_the_lockout_is_per_ip_and_ends_after_the_window(): void
    {
        $this->fromIp('198.51.100.5');

        foreach (range(1, 3) as $attempt) {
            $this->withUnknownKey()->getJson(self::NEAREST)->assertUnauthorized();
        }

        $this->withUnknownKey()->getJson(self::NEAREST)->assertTooManyRequests();

        $this->fromIp('198.51.100.6');
        $this->withApiKey()->getJson(self::NEAREST)->assertOk();

        $this->fromIp('198.51.100.5');
        $this->travel(61)->seconds();
        $this->withApiKey()->getJson(self::NEAREST)->assertOk();
    }

    public function test_valid_key_traffic_does_not_use_up_the_failed_key_budget(): void
    {
        $this->fromIp('198.51.100.7');
        $this->withApiKey(fn (Factory $factory): Factory => $factory->for(User::factory()->pro()));

        foreach (range(1, 10) as $request) {
            $this->getJson(self::NEAREST)->assertOk();
        }

        $this->withUnknownKey()->getJson(self::NEAREST)->assertUnauthorized();
    }

    public function test_city_searches_have_a_tighter_per_ip_limit_than_plain_reads(): void
    {
        $this->fromIp('198.51.100.8');

        $this->getJson('/api/v1/cities?q=Col')->assertOk();
        $this->getJson('/api/v1/cities?q=Kan')->assertOk();
        $this->getJson('/api/v1/cities?q=Gal')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After')
            ->assertHeader('Content-Type', 'application/problem+json');

        $this->getJson('/api/v1/cities')->assertOk();

        $this->fromIp('198.51.100.9');
        $this->getJson('/api/v1/cities?q=Col')->assertOk();
    }

    public function test_cursor_pages_have_a_daily_per_ip_budget(): void
    {
        $this->seed(GeoDataSeeder::class);
        $this->fromIp('198.51.100.10');

        $cursor = $this->getJson('/api/v1/cities?limit=1')->assertOk()->json('next_cursor');

        foreach (range(1, 2) as $page) {
            $cursor = $this->getJson('/api/v1/cities?limit=1&cursor='.urlencode($cursor))
                ->assertOk()
                ->json('next_cursor');
        }

        $blocked = $this->getJson('/api/v1/cities?limit=1&cursor='.urlencode($cursor))
            ->assertTooManyRequests()
            ->assertHeader('Content-Type', 'application/problem+json');
        $this->assertGreaterThan(
            60,
            (int) $blocked->headers->get('Retry-After'),
            'A spent daily page budget should not reset after a minute.',
        );

        $this->getJson('/api/v1/cities?limit=1')->assertOk();

        $this->fromIp('198.51.100.11');
        $this->getJson('/api/v1/cities?limit=1&cursor='.urlencode($cursor))->assertOk();
    }

    private function fromIp(string $ip): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    private function withUnknownKey(): static
    {
        return $this->withHeader('Authorization', 'Bearer geo_test_'.str_repeat('x', ApiKeyGenerator::SECRET_LENGTH));
    }
}
