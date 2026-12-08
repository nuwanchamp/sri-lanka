<?php

namespace Tests\OkfEval;

use Database\Seeders\GeoDataSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Osteel\OpenApi\Testing\ValidatorBuilder;
use Osteel\OpenApi\Testing\ValidatorInterface;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * OKF journey — M2 acceptance tests (grader). Written by the coach, not part of the app suite.
 * Runs against the full seeded dataset (real nulls, real names), not hand-made fixtures.
 */
class M2AcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private static ?ValidatorInterface $validator = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(GeoDataSeeder::class);
    }

    public function test_walking_every_city_page_returns_each_active_city_exactly_once(): void
    {
        $expectedIds = DB::table('cities')->whereNull('deleted_at')->orderBy('id')->pluck('id')->all();

        $collectedIds = $this->walkCityPages('/api/v1/cities?limit=100');
        sort($collectedIds);

        $this->assertSame(count($collectedIds), count(array_unique($collectedIds)), 'Some cities appeared on more than one page.');
        $this->assertSame($expectedIds, $collectedIds, 'Paging through all cities skipped or invented rows.');
    }

    public function test_walking_a_filtered_city_list_with_an_odd_page_size_matches_the_database(): void
    {
        $expectedIds = DB::table('cities')->whereNull('deleted_at')->where('district_id', 5)->orderBy('id')->pluck('id')->all();

        $collectedIds = $this->walkCityPages('/api/v1/cities?district_id=5&limit=7');
        sort($collectedIds);

        $this->assertSame($expectedIds, $collectedIds);
    }

    public function test_postcode_00100_round_trips_over_http_as_a_string(): void
    {
        $show = $this->getJson('/api/v1/cities/1837')->assertOk();
        $this->assertSame('00100', $show->json('data.postcode'));
        $this->assertStringContainsString('"postcode":"00100"', $show->getContent());

        $byCode = $this->getJson('/api/v1/postal-codes/00100/cities')->assertOk();
        $this->assertSame('00100', $byCode->json('data.code'));
        $this->assertContains(1837, array_column($byCode->json('data.cities'), 'id'));
    }

    public function test_responses_built_from_real_data_match_the_contract(): void
    {
        $uris = [
            '/api/v1/provinces',
            '/api/v1/provinces/1',
            '/api/v1/provinces/1/districts',
            '/api/v1/districts',
            '/api/v1/districts/5',
            '/api/v1/cities/1027',
            '/api/v1/cities/1837',
            '/api/v1/postal-codes/00100/cities',
        ];

        foreach ($uris as $uri) {
            $this->assertMatchesContract($this->getJson($uri)->assertOk());
        }

        // Since M3.2, nearest requires an API key.
        $this->assertMatchesContract(
            $this->withApiKey()->getJson('/api/v1/cities/nearest?lat=7.2906&lng=80.6337&limit=20')->assertOk()
        );
    }

    public function test_every_api_route_is_documented_and_every_documented_path_is_routed(): void
    {
        $spec = Yaml::parseFile(base_path('docs/openapi.yaml'));

        $documented = collect($spec['paths'])
            ->flatMap(fn (array $operations, string $path) => collect(array_keys($operations))
                ->filter(fn (string $method): bool => in_array($method, ['get', 'post', 'put', 'patch', 'delete'], true))
                ->map(fn (string $method): string => strtoupper($method).' '.$this->normalisePath('/api'.$path)))
            ->sort()->values()->all();

        $routed = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (LaravelRoute $route): bool => str_starts_with($route->uri(), 'api/'))
            ->flatMap(fn (LaravelRoute $route) => collect($route->methods())
                ->reject(fn (string $method): bool => $method === 'HEAD')
                ->map(fn (string $method): string => $method.' '.$this->normalisePath('/'.$route->uri())))
            ->sort()->values()->all();

        $this->assertSame([], array_values(array_diff($routed, $documented)), 'Routes missing from the spec (shadow endpoints, OWASP API9).');
        $this->assertSame([], array_values(array_diff($documented, $routed)), 'Spec paths with no route (the docs promise something that does not exist).');
    }

    public function test_error_responses_never_leak_debug_details_even_with_debug_on(): void
    {
        config(['app.debug' => true]);

        $responses = [
            'unknown route' => $this->getJson('/api/v1/nope'),
            'unknown city' => $this->getJson('/api/v1/cities/999999'),
            'wrong method' => $this->postJson('/api/v1/provinces'),
            'invalid input' => $this->getJson('/api/v1/cities?limit=abc'),
        ];

        foreach ($responses as $label => $response) {
            $this->assertStringStartsWith('application/problem+json', (string) $response->headers->get('Content-Type'), "$label is not problem+json");
            foreach (['trace', 'exception', 'file', 'line'] as $leakedKey) {
                $this->assertArrayNotHasKey($leakedKey, $response->json(), "$label leaks '$leakedKey' with debug on (OWASP API8).");
            }
        }
    }

    public function test_size_limits_are_enforced_on_every_list_that_accepts_one(): void
    {
        $this->getJson('/api/v1/cities?limit=101')->assertUnprocessable();
        $this->withApiKey()->getJson('/api/v1/cities/nearest?lat=7&lng=80&limit=21')->assertUnprocessable();
        $this->getJson('/api/v1/cities?q='.str_repeat('a', 256))->assertUnprocessable();
    }

    public function test_tampered_cursors_are_rejected_as_input_errors_not_server_errors(): void
    {
        $tampered = [
            'not base64/json' => 'hello',
            'missing id' => base64_encode(json_encode(['name_en' => 'Kandy', '_pointsToNextItems' => true])),
            'array instead of a name' => base64_encode(json_encode(['name_en' => ['x'], 'id' => 1, '_pointsToNextItems' => true])),
        ];

        foreach ($tampered as $label => $cursor) {
            $status = $this->getJson('/api/v1/cities?cursor='.urlencode($cursor))->status();
            $this->assertSame(422, $status, "Cursor '$label' returned $status.");
        }
    }

    public function test_second_page_query_reads_the_index_in_order_without_a_temporary_sort(): void
    {
        $cursor = $this->getJson('/api/v1/cities?limit=25')->json('next_cursor');

        $captured = [];
        DB::listen(function (QueryExecuted $query) use (&$captured): void {
            if (str_contains($query->sql, '"cities"') && str_contains(strtolower($query->sql), 'order by')) {
                $captured[] = $query;
            }
        });

        $this->getJson('/api/v1/cities?limit=25&cursor='.urlencode($cursor))->assertOk();

        $this->assertNotEmpty($captured, 'Could not capture the page-2 query.');
        $plan = collect(DB::select('EXPLAIN QUERY PLAN '.$captured[0]->sql, $captured[0]->bindings))->pluck('detail')->implode(' | ');

        $this->assertStringContainsString('USING', $plan, "Page-2 query does not use an index: $plan");
        $this->assertStringNotContainsString('TEMP B-TREE', $plan, "Page-2 query sorts in a temporary table: $plan");
    }

    /**
     * @return list<int>
     */
    private function walkCityPages(string $firstUri): array
    {
        $ids = [];
        $uri = $firstUri;

        for ($page = 0; $page < 500; $page++) {
            $response = $this->getJson($uri)->assertOk();
            $this->assertMatchesContract($response);

            $ids = [...$ids, ...array_column($response->json('data'), 'id')];
            $cursor = $response->json('next_cursor');

            if ($cursor === null) {
                return $ids;
            }

            $uri = $firstUri.'&cursor='.urlencode($cursor);
        }

        $this->fail('Pagination never reached a null next_cursor.');
    }

    private function assertMatchesContract(TestResponse $response): void
    {
        self::$validator ??= ValidatorBuilder::fromYamlFile(base_path('docs/openapi.yaml'))->getValidator();

        $request = $response->baseRequest;
        $this->assertTrue(
            self::$validator->validate($response->baseResponse, $request->getPathInfo(), strtolower($request->getMethod())),
        );
    }

    private function normalisePath(string $path): string
    {
        return preg_replace('/\{[^}]+\}/', '{}', $path);
    }
}
