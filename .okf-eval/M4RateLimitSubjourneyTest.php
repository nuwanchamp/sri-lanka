<?php

namespace Tests\OkfEval;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * OKF journey — M4 "RateLimit & Quotas" sub-journey grader. Written by the coach, not part of the app suite.
 * Checks the api-key and per-IP limiters over HTTP only.
 * Updated 2026-12-12 for M4 kata 1: the api-key limit now comes from geo.plans and is counted per user, not per key.
 */
class M4RateLimitSubjourneyTest extends TestCase
{
    use RefreshDatabase;

    private const NEAREST = '/api/v1/cities/nearest?lat=6.9&lng=79.8';

    /**
     * Since M4 kata 1 the api-key limit comes from the owner's plan; a factory user is on the free plan.
     */
    private function limitFreePlanTo(int $perMinute): void
    {
        config(['geo.plans.free' => ['per_minute' => $perMinute, 'per_day' => 1000]]);
    }

    public function test_the_api_key_limit_is_read_from_config_at_request_time(): void
    {
        $this->limitFreePlanTo(1);

        $this->withApiKey();
        $this->getJson(self::NEAREST)
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '1')
            ->assertHeader('X-RateLimit-Remaining', '0');

        $this->getJson(self::NEAREST)
            ->assertTooManyRequests()
            ->assertHeader('Retry-After')
            ->assertHeader('X-RateLimit-Reset')
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('status', 429);
    }

    public function test_keys_of_different_users_have_separate_buckets(): void
    {
        $this->limitFreePlanTo(1);

        $this->withApiKey()->getJson(self::NEAREST)->assertOk();
        $this->getJson(self::NEAREST)->assertTooManyRequests();

        $this->withApiKey()->getJson(self::NEAREST)->assertOk();
    }

    public function test_unknown_keys_get_401_not_429_and_do_not_touch_a_valid_key_budget(): void
    {
        $this->limitFreePlanTo(1);

        foreach (range(1, 3) as $attempt) {
            $this->withHeader('Authorization', 'Bearer geo_test_'.str_repeat('x', \App\Services\ApiKeyGenerator::SECRET_LENGTH))
                ->getJson(self::NEAREST)
                ->assertUnauthorized();
        }

        $this->withApiKey()->getJson(self::NEAREST)->assertOk();
    }

    public function test_the_api_key_bucket_resets_after_the_window(): void
    {
        $this->limitFreePlanTo(1);

        $this->withApiKey()->getJson(self::NEAREST)->assertOk();
        $this->getJson(self::NEAREST)->assertTooManyRequests();

        $this->travel(61)->seconds();

        $this->getJson(self::NEAREST)->assertOk();
    }

    public function test_each_ip_has_its_own_public_bucket(): void
    {
        config(['geo.rate_limits.public_per_minute' => 1]);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10']);
        $this->getJson('/api/v1/provinces')->assertOk();
        $this->getJson('/api/v1/districts')->assertTooManyRequests();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.20']);
        $this->getJson('/api/v1/provinces')->assertOk();
    }

    public function test_an_exhausted_public_bucket_does_not_block_keyed_or_account_routes(): void
    {
        config(['geo.rate_limits.public_per_minute' => 1]);
        $this->limitFreePlanTo(5);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.30']);
        $this->getJson('/api/v1/provinces')->assertOk();
        $this->getJson('/api/v1/provinces')->assertTooManyRequests();

        $this->getJson('/api/v1/api-keys')->assertUnauthorized();
        $this->withApiKey()->getJson(self::NEAREST)->assertOk();
    }
}
