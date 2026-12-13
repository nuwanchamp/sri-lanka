<?php

namespace Tests\OkfEval;

use App\Models\User;
use App\Plan;
use App\Services\ApiKeyGenerator;
use Database\Seeders\GeoDataSeeder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Osteel\OpenApi\Testing\ValidatorBuilder;
use Osteel\OpenApi\Testing\ValidatorInterface;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * OKF journey — M4 "Rate limits & quotas" acceptance test. Written by the coach, not part of the app suite.
 * End-to-end stories across the M4 work (plans, login, anti-scraping, the contract), using the real seeded data
 * and the production config values unless a story says otherwise.
 */
class M4AcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private const NEAREST = '/api/v1/cities/nearest?lat=7.2906&lng=80.6337';

    private static ?ValidatorInterface $validator = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(GeoDataSeeder::class);
    }

    public function test_a_free_partner_with_two_keys_shares_one_daily_quota_and_an_upgrade_lifts_it(): void
    {
        config(['geo.plans.free' => ['per_minute' => 100, 'per_day' => 3]]);
        $partner = User::factory()->free()->create();
        $this->fromIp('198.18.0.1');

        $this->withKeyFor($partner)->getJson(self::NEAREST)->assertOk();
        $this->getJson(self::NEAREST)->assertOk();
        $this->withKeyFor($partner)->getJson(self::NEAREST)->assertOk();

        $blocked = $this->getJson(self::NEAREST)->assertTooManyRequests();
        $this->assertRateLimitProblem($blocked, 'plan quota');
        $this->assertGreaterThan(60, (int) $blocked->headers->get('Retry-After'), 'A spent daily quota should not reset within a minute.');

        $partner->forceFill(['plan' => Plan::Pro])->save();
        $this->getJson(self::NEAREST)->assertOk();
    }

    public function test_a_scraper_walking_every_page_is_stopped_without_blocking_partners_or_first_pages(): void
    {
        config(['geo.rate_limits.public_per_minute' => 1000, 'geo.rate_limits.cursor_pages_per_day' => 5]);
        $this->fromIp('198.18.0.2');

        $cursor = $this->getJson('/api/v1/cities?limit=100')->assertOk()->json('next_cursor');
        $blocked = null;

        for ($page = 0; $page < 30 && $cursor !== null; $page++) {
            $response = $this->getJson('/api/v1/cities?limit=100&cursor='.urlencode($cursor));

            if ($response->status() === 429) {
                $blocked = $response;
                break;
            }

            $cursor = $response->assertOk()->json('next_cursor');
        }

        $this->assertNotNull($blocked, 'A single IP walked every city page without hitting the cursor budget.');
        $this->assertSame(5, $page, 'The cursor budget did not stop the walk at the configured page count.');
        $this->assertRateLimitProblem($blocked, 'cursor walk');

        $this->getJson('/api/v1/cities?limit=100')->assertOk();
        $this->withApiKey()->getJson(self::NEAREST)->assertOk();
    }

    public function test_a_botnet_guessing_one_password_is_stopped_but_the_owner_still_gets_in(): void
    {
        config(['geo.rate_limits.login_failures_per_email_per_hour' => 10]);
        User::factory()->create(['email' => 'owner@example.com']);
        $this->login('owner@example.com', 'password', '198.18.1.1')->assertCreated();

        foreach (range(1, 10) as $bot) {
            $this->login('owner@example.com', 'guess-'.$bot, "198.18.2.{$bot}")->assertUnprocessable();
        }

        $botBlocked = $this->login('owner@example.com', 'password', '198.18.2.99')->assertTooManyRequests();
        $this->assertRateLimitProblem($botBlocked, 'login');

        $this->login('owner@example.com', 'password', '198.18.1.1')->assertCreated();
    }

    public function test_a_fake_key_flood_is_cut_off_and_real_partners_elsewhere_are_unaffected(): void
    {
        $this->fromIp('198.18.3.1');
        $fakeKey = 'Bearer geo_live_'.str_repeat('z', ApiKeyGenerator::SECRET_LENGTH);
        $limit = (int) config('geo.rate_limits.failed_keys_per_minute');

        foreach (range(1, $limit) as $attempt) {
            $this->withHeader('Authorization', $fakeKey)->getJson(self::NEAREST)->assertUnauthorized();
        }

        $flood = $this->withHeader('Authorization', $fakeKey)->getJson(self::NEAREST)->assertTooManyRequests();
        $this->assertRateLimitProblem($flood, 'failed keys');

        $this->fromIp('198.18.3.2')->withApiKey()->getJson(self::NEAREST)->assertOk();
    }

    public function test_page_size_caps_still_hold(): void
    {
        $this->getJson('/api/v1/cities?limit=101')->assertUnprocessable();
        $this->getJson('/api/v1/cities?limit=100')->assertOk();
        $this->withApiKey()->getJson(self::NEAREST.'&limit=21')->assertUnprocessable();
    }

    public function test_the_problem_types_in_the_code_and_in_the_spec_are_the_same_set(): void
    {
        $spec = Yaml::parseFile(base_path('docs/openapi.yaml'));
        $documented = $spec['components']['schemas']['RateLimitProblem']['properties']['type']['enum'] ?? [];

        $inCode = collect(File::allFiles(app_path()))
            ->flatMap(function (\SplFileInfo $file): array {
                preg_match_all('#https?://[^\'"\s]+/problems/[^\'"\s]+#', (string) file_get_contents($file->getPathname()), $matches);

                return $matches[0];
            })
            ->unique()->sort()->values()->all();

        sort($documented);

        $this->assertNotEmpty($inCode, 'Found no problem type URIs in app/.');
        $this->assertSame($documented, $inCode, 'Problem types used in app/ and listed in RateLimitProblem.type differ.');
    }

    private function assertRateLimitProblem(TestResponse $response, string $label): void
    {
        $this->assertStringStartsWith('application/problem+json', (string) $response->headers->get('Content-Type'), "$label: not problem+json.");
        $this->assertGreaterThanOrEqual(1, (int) $response->headers->get('Retry-After'), "$label: missing Retry-After.");
        $this->assertNotSame('about:blank', $response->json('type'), "$label: no problem type.");

        self::$validator ??= ValidatorBuilder::fromYamlFile(base_path('docs/openapi.yaml'))->getValidator();
        $request = $response->baseRequest;
        $this->assertTrue(
            self::$validator->validate($response->baseResponse, $request->getPathInfo(), strtolower($request->getMethod())),
            "$label: 429 does not match the spec.",
        );
    }

    private function withKeyFor(User $owner): static
    {
        return $this->withApiKey(fn (Factory $factory): Factory => $factory->for($owner));
    }

    private function fromIp(string $ip): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    private function login(string $email, string $password, string $ip): TestResponse
    {
        return $this->fromIp($ip)->postJson('/api/v1/auth/tokens', [
            'email' => $email,
            'password' => $password,
            'device_name' => 'acceptance',
        ]);
    }
}
