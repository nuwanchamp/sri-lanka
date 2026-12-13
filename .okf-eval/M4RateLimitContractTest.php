<?php

namespace Tests\OkfEval;

use App\Services\ApiKeyGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Osteel\OpenApi\Testing\ValidatorBuilder;
use Osteel\OpenApi\Testing\ValidatorInterface;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * OKF journey — M4 kata 4 "429s in the contract" grader. Written by the coach, not part of the app suite.
 * Checks that every throttled operation documents its 429 and rate-limit headers, that every cause of a 429
 * returns a response matching the spec, that each cause has its own problem type, and that the docs were rebuilt.
 */
class M4RateLimitContractTest extends TestCase
{
    use RefreshDatabase;

    private const NEAREST = '/api/v1/cities/nearest?lat=6.9&lng=79.8';

    private static ?ValidatorInterface $validator = null;

    /** @var array<string, mixed>|null */
    private static ?array $spec = null;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'geo.rate_limits.public_per_minute' => 100,
            'geo.rate_limits.failed_keys_per_minute' => 100,
            'geo.rate_limits.search_per_minute' => 100,
            'geo.rate_limits.cursor_pages_per_day' => 100,
            'geo.rate_limits.login_failures_per_email_per_hour' => 100,
            'geo.plans.free' => ['per_minute' => 100, 'per_day' => 1000],
        ]);
    }

    public function test_every_throttled_operation_documents_a_429(): void
    {
        $missing = collect($this->throttledOperations())
            ->reject(fn (array $operation): bool => isset($operation['spec']['responses']['429']))
            ->keys()->values()->all();

        $this->assertSame([], $missing, 'Throttled operations with no 429 in the spec.');
    }

    public function test_every_documented_429_is_problem_json_with_a_required_retry_after(): void
    {
        foreach ($this->throttledOperations() as $label => $operation) {
            $response = $this->resolve($operation['spec']['responses']['429'] ?? []);

            $this->assertArrayHasKey('application/problem+json', $response['content'] ?? [], "$label: 429 is not problem+json.");
            $retryAfter = $this->resolve($response['headers']['Retry-After'] ?? []);
            $this->assertTrue($retryAfter['required'] ?? false, "$label: 429 does not require Retry-After.");
        }
    }

    public function test_throttled_operations_document_rate_limit_headers_on_success(): void
    {
        foreach ($this->throttledOperations() as $label => $operation) {
            $success = $operation['spec']['responses']['200'] ?? $operation['spec']['responses']['201'] ?? [];
            $headers = $this->resolve($success)['headers'] ?? [];

            $this->assertArrayHasKey('X-RateLimit-Limit', $headers, "$label: success response does not document X-RateLimit-Limit.");
            $this->assertArrayHasKey('X-RateLimit-Remaining', $headers, "$label: success response does not document X-RateLimit-Remaining.");
        }
    }

    public function test_every_cause_of_a_429_matches_the_contract(): void
    {
        foreach ($this->triggerEveryCause() as $cause => $response) {
            $response->assertTooManyRequests()->assertHeader('Retry-After');
            $this->assertMatchesContract($response, $cause);
        }
    }

    public function test_each_cause_has_its_own_problem_type_listed_in_the_spec(): void
    {
        $responses = $this->triggerEveryCause();
        $specText = (string) file_get_contents(base_path('docs/openapi.yaml'));
        $types = [];

        foreach ($responses as $cause => $response) {
            $type = (string) $response->json('type');
            $detail = (string) $response->json('detail');

            $this->assertNotSame('about:blank', $type, "$cause: 429 still uses type about:blank.");
            $this->assertMatchesRegularExpression('#^https?://#', $type, "$cause: problem type should be an absolute URI.");
            $this->assertStringContainsString($type, $specText, "$cause: problem type $type is not documented in the spec.");
            $this->assertNotSame('', $detail, "$cause: 429 has no detail.");
            $this->assertNotSame('Too Many Attempts.', $detail, "$cause: detail is the generic framework message; say what the client should do.");

            $types[$cause] = $type;
        }

        $logins = [$types['login (email + IP)'], $types['login (per email)']];
        unset($types['login (email + IP)'], $types['login (per email)']);
        $this->assertCount(1, array_unique($logins), 'Both login throttles should share one problem type (no hint about which bucket filled).');
        $types['login'] = $logins[0];

        $this->assertSame(
            count($types),
            count(array_unique($types)),
            'Different causes share a problem type: '.json_encode($types),
        );
    }

    /**
     * Added 2026-12-13 after the kata 4 review: the type must name the limiter that fired, not a guess from the URL.
     */
    public function test_a_full_public_bucket_on_a_search_request_reports_the_public_cause(): void
    {
        config(['geo.rate_limits.public_per_minute' => 1]);
        $this->fromIp('192.0.2.20');

        $this->getJson('/api/v1/provinces')->assertOk();
        $publicType = $this->getJson('/api/v1/provinces')->assertTooManyRequests()->json('type');

        $this->fromIp('192.0.2.21');
        $this->getJson('/api/v1/cities?q=Col')->assertOk();
        $searchRequest = $this->getJson('/api/v1/cities?q=Kan')->assertTooManyRequests();

        $this->assertSame(
            $publicType,
            $searchRequest->json('type'),
            'The public bucket filled, but the 429 blames the search limit (the search bucket has 100 left).',
        );
    }

    /**
     * Added 2026-12-13 after the kata 4 review: rate-limit headers must describe the bucket that actually filled.
     */
    public function test_the_per_email_login_429_reports_the_per_email_limit_in_its_headers(): void
    {
        config(['geo.rate_limits.login_failures_per_email_per_hour' => 3]);
        $login = ['email' => 'target@example.com', 'password' => 'wrong', 'device_name' => 'grader'];

        foreach (['192.0.2.31', '192.0.2.32', '192.0.2.33'] as $ip) {
            $this->fromIp($ip)->postJson('/api/v1/auth/tokens', $login)->assertUnprocessable();
        }

        $blocked = $this->fromIp('192.0.2.34')->postJson('/api/v1/auth/tokens', $login)->assertTooManyRequests();

        if ($blocked->headers->has('X-RateLimit-Limit')) {
            $this->assertSame('3', $blocked->headers->get('X-RateLimit-Limit'), 'X-RateLimit-Limit does not match the per-email bucket that filled.');
        }

        $this->assertGreaterThan(60, (int) $blocked->headers->get('Retry-After'));
    }

    public function test_the_rendered_docs_include_every_problem_type(): void
    {
        $html = str_replace('\/', '/', (string) file_get_contents(base_path('docs/index.html')));

        foreach ($this->triggerEveryCause() as $cause => $response) {
            $type = (string) $response->json('type');
            $this->assertStringContainsString($type, $html, "$cause: docs/index.html does not mention $type; rebuild the docs.");
        }
    }

    /**
     * @return array<string, TestResponse>
     */
    private function triggerEveryCause(): array
    {
        $responses = [];

        config(['geo.rate_limits.public_per_minute' => 1]);
        $this->fromIp('192.0.2.1')->getJson('/api/v1/provinces');
        $responses['public reads'] = $this->getJson('/api/v1/provinces');
        config(['geo.rate_limits.public_per_minute' => 100]);

        config(['geo.rate_limits.search_per_minute' => 1]);
        $this->fromIp('192.0.2.2')->getJson('/api/v1/cities?q=Col');
        $responses['city search'] = $this->getJson('/api/v1/cities?q=Kan');

        config(['geo.rate_limits.cursor_pages_per_day' => 1]);
        $this->fromIp('192.0.2.3')->getJson('/api/v1/cities?cursor=abc');
        $responses['cursor pages'] = $this->getJson('/api/v1/cities?cursor=abc');

        config(['geo.plans.free' => ['per_minute' => 1, 'per_day' => 1000]]);
        $this->fromIp('192.0.2.4')->withApiKey()->getJson(self::NEAREST);
        $responses['plan quota'] = $this->getJson(self::NEAREST);

        config(['geo.rate_limits.failed_keys_per_minute' => 1]);
        $unknownKey = 'Bearer geo_test_'.str_repeat('x', ApiKeyGenerator::SECRET_LENGTH);
        $this->fromIp('192.0.2.5')->withHeader('Authorization', $unknownKey)->getJson(self::NEAREST);
        $responses['failed api keys'] = $this->getJson(self::NEAREST);

        $this->withoutHeader('Authorization');
        $login = ['email' => 'nobody@example.com', 'password' => 'wrong', 'device_name' => 'grader'];
        $this->fromIp('192.0.2.6');
        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/v1/auth/tokens', $login);
        }
        $responses['login (email + IP)'] = $this->postJson('/api/v1/auth/tokens', $login);

        config(['geo.rate_limits.login_failures_per_email_per_hour' => 1]);
        $other = ['email' => 'someone@example.com', 'password' => 'wrong', 'device_name' => 'grader'];
        $this->fromIp('192.0.2.7')->postJson('/api/v1/auth/tokens', $other);
        $responses['login (per email)'] = $this->fromIp('192.0.2.8')->postJson('/api/v1/auth/tokens', $other);

        return $responses;
    }

    /**
     * Every api route with a throttle:* middleware, mapped to its operation in the spec.
     *
     * @return array<string, array{spec: array<string, mixed>}>
     */
    private function throttledOperations(): array
    {
        $paths = $this->spec()['paths'] ?? [];
        $operations = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            /** @var LaravelRoute $route */
            if (! str_starts_with($route->uri(), 'api/')) {
                continue;
            }

            $throttled = collect($route->gatherMiddleware())
                ->contains(fn (mixed $middleware): bool => is_string($middleware) && str_starts_with($middleware, 'throttle:'));

            if (! $throttled) {
                continue;
            }

            $specPath = $this->findSpecPath($paths, '/'.substr($route->uri(), strlen('api/')));

            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }

                $label = $method.' /'.$route->uri();
                $this->assertNotNull($specPath, "$label is not in the spec at all.");
                $operations[$label] = ['spec' => $paths[$specPath][strtolower($method)] ?? []];
            }
        }

        $this->assertNotEmpty($operations, 'Found no throttled routes.');

        return $operations;
    }

    /**
     * @param  array<string, mixed>  $paths
     */
    private function findSpecPath(array $paths, string $routePath): ?string
    {
        $normalise = fn (string $path): string => preg_replace('/\{[^}]+\}/', '{}', $path);

        foreach (array_keys($paths) as $specPath) {
            if ($normalise($specPath) === $normalise($routePath)) {
                return $specPath;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function resolve(array $node): array
    {
        while (isset($node['$ref'])) {
            $node = collect(explode('/', substr($node['$ref'], 2)))
                ->reduce(fn (mixed $carry, string $key): mixed => $carry[$key] ?? [], $this->spec());
        }

        return $node;
    }

    /**
     * @return array<string, mixed>
     */
    private function spec(): array
    {
        return self::$spec ??= Yaml::parseFile(base_path('docs/openapi.yaml'));
    }

    private function fromIp(string $ip): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    private function assertMatchesContract(TestResponse $response, string $cause): void
    {
        self::$validator ??= ValidatorBuilder::fromYamlFile(base_path('docs/openapi.yaml'))->getValidator();

        $request = $response->baseRequest;

        try {
            $valid = self::$validator->validate($response->baseResponse, $request->getPathInfo(), strtolower($request->getMethod()));
        } catch (\Throwable $exception) {
            $this->fail("$cause: 429 does not match the spec: ".$exception->getMessage());
        }

        $this->assertTrue($valid, "$cause: 429 does not match the spec.");
    }
}
