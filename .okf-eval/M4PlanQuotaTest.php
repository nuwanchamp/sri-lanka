<?php

namespace Tests\OkfEval;

use App\Models\User;
use App\Plan;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * OKF journey — M4 kata 1 "plan quotas" grader. Written by the coach, not part of the app suite.
 * Checks over HTTP only that the api-key limiter reads the owner's plan and counts per account.
 */
class M4PlanQuotaTest extends TestCase
{
    use RefreshDatabase;

    private const NEAREST = '/api/v1/cities/nearest?lat=6.9&lng=79.8';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'geo.plans.free' => ['per_minute' => 2, 'per_day' => 100],
            'geo.plans.pro' => ['per_minute' => 4, 'per_day' => 100],
        ]);
    }

    public function test_a_free_user_gets_the_free_per_minute_limit_from_config(): void
    {
        $this->withKeyFor(User::factory()->free()->create());

        $this->getJson(self::NEAREST)->assertOk();
        $this->getJson(self::NEAREST)->assertOk();

        $this->getJson(self::NEAREST)
            ->assertTooManyRequests()
            ->assertHeader('Retry-After')
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('status', 429);
    }

    public function test_a_pro_user_gets_the_higher_pro_limit(): void
    {
        $this->withKeyFor(User::factory()->pro()->create());

        foreach (range(1, 4) as $request) {
            $this->getJson(self::NEAREST)->assertOk();
        }

        $this->getJson(self::NEAREST)->assertTooManyRequests();
    }

    public function test_all_keys_of_one_user_share_one_bucket(): void
    {
        $partner = User::factory()->free()->create();

        $this->withKeyFor($partner)->getJson(self::NEAREST)->assertOk();
        $this->withKeyFor($partner)->getJson(self::NEAREST)->assertOk();

        $this->getJson(self::NEAREST)->assertTooManyRequests();
    }

    public function test_one_user_using_up_their_quota_does_not_affect_another_user(): void
    {
        $this->withKeyFor(User::factory()->free()->create());
        $this->getJson(self::NEAREST)->assertOk();
        $this->getJson(self::NEAREST)->assertOk();
        $this->getJson(self::NEAREST)->assertTooManyRequests();

        $this->withKeyFor(User::factory()->free()->create())
            ->getJson(self::NEAREST)
            ->assertOk();
    }

    public function test_the_daily_quota_still_blocks_after_the_minute_window_resets(): void
    {
        config(['geo.plans.free' => ['per_minute' => 2, 'per_day' => 3]]);
        $this->withKeyFor(User::factory()->free()->create());

        $this->getJson(self::NEAREST)->assertOk();
        $this->getJson(self::NEAREST)->assertOk();
        $this->getJson(self::NEAREST)->assertTooManyRequests();

        $this->travel(61)->seconds();

        $this->getJson(self::NEAREST)->assertOk();

        $dailyBlock = $this->getJson(self::NEAREST)->assertTooManyRequests();
        $this->assertGreaterThan(
            60,
            (int) $dailyBlock->headers->get('Retry-After'),
            'A full daily quota should say "come back later today", not "in a minute".',
        );

        $this->travel(1)->days();

        $this->getJson(self::NEAREST)->assertOk();
    }

    public function test_an_upgrade_to_pro_takes_effect_on_the_next_request(): void
    {
        $partner = User::factory()->free()->create();
        $this->withKeyFor($partner);

        $this->getJson(self::NEAREST)->assertOk();
        $this->getJson(self::NEAREST)->assertOk();
        $this->getJson(self::NEAREST)->assertTooManyRequests();

        $partner->forceFill(['plan' => Plan::Pro])->save();

        $this->getJson(self::NEAREST)->assertOk();
    }

    private function withKeyFor(User $owner): static
    {
        return $this->withApiKey(fn (Factory $factory): Factory => $factory->for($owner));
    }
}
