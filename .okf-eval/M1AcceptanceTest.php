<?php

namespace Tests\OkfEval;

use App\Models\City;
use Database\Seeders\GeoDataSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * OKF journey — M1 acceptance tests (grader). Written by the coach, not part of the app suite.
 */
class M1AcceptanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_database_seed_runs_twice(): void
    {
        $this->artisan('db:seed', ['--no-interaction' => true])->assertSuccessful();
        $this->artisan('db:seed', ['--no-interaction' => true])->assertSuccessful();

        $this->assertDatabaseCount('provinces', 9);
        $this->assertDatabaseCount('districts', 25);
        $this->assertSame(1846, DB::table('cities')->whereNull('deleted_at')->count());
    }

    public function test_postcode_with_leading_zero_round_trips_as_string_through_the_model(): void
    {
        $this->seed(GeoDataSeeder::class);

        $this->assertSame('00100', City::query()->findOrFail(1837)->postcode);
    }

    public function test_seeded_cities_satisfy_the_openapi_city_schema(): void
    {
        $this->seed(GeoDataSeeder::class);

        $spec = Yaml::parseFile(base_path('docs/openapi.yaml'));
        $citySchema = $spec['components']['schemas']['City'];
        $pattern = '/'.$citySchema['properties']['postcode']['pattern'].'/D';

        foreach ($citySchema['required'] as $property) {
            $this->assertTrue(Schema::hasColumn('cities', $property), "Spec requires City.$property but the column is missing.");

            $types = (array) $citySchema['properties'][$property]['type'];
            if (! in_array('null', $types, true)) {
                $this->assertSame(0, DB::table('cities')->whereNull($property)->count(), "City.$property is not nullable in the spec but has nulls.");
            }
        }

        $badPostcodes = DB::table('cities')
            ->whereNotNull('postcode')
            ->pluck('postcode')
            ->reject(fn (string $postcode): bool => preg_match($pattern, $postcode) === 1);

        $this->assertCount(0, $badPostcodes, 'Postcodes violating the spec pattern: '.$badPostcodes->implode(', '));
    }

    public function test_read_endpoint_queries_use_indexes(): void
    {
        $this->seed(GeoDataSeeder::class);

        $queries = [
            'district list' => "SELECT * FROM cities WHERE district_id = 5 ORDER BY id LIMIT 20",
            'postcode lookup' => "SELECT * FROM cities WHERE postcode = '00100'",
            'starts-with search' => "SELECT * FROM cities WHERE name_en LIKE 'Kan%'",
        ];

        foreach ($queries as $label => $sql) {
            $plan = collect(DB::select('EXPLAIN QUERY PLAN '.$sql))->pluck('detail')->implode(' | ');

            $this->assertStringContainsString('USING', $plan, "$label does not use an index: $plan");
            $this->assertStringNotContainsString('TEMP B-TREE', $plan, "$label needs an extra sort: $plan");
        }
    }

    public function test_reseed_keeps_rows_referenced_by_a_restrict_foreign_key(): void
    {
        $this->seed(GeoDataSeeder::class);

        Schema::create('okf_eval_references', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('city_id')->constrained('cities')->restrictOnDelete();
        });
        DB::table('okf_eval_references')->insert(['city_id' => 412]);
        $kandyBefore = DB::table('cities')->where('id', 412)->value('name_en');

        $this->seed(GeoDataSeeder::class);

        $this->assertSame($kandyBefore, DB::table('cities')->where('id', 412)->value('name_en'));
        $this->assertNull(DB::table('cities')->where('id', 412)->value('deleted_at'));
    }

    public function test_city_missing_from_data_is_soft_deleted_not_removed(): void
    {
        $this->seed(GeoDataSeeder::class);
        DB::table('cities')->insert(['id' => 50000, 'district_id' => 1, 'name_en' => 'Gone Town']);

        $this->seed(GeoDataSeeder::class);

        $this->assertDatabaseHas('cities', ['id' => 50000]);
        $this->assertNotNull(DB::table('cities')->where('id', 50000)->value('deleted_at'));
        $this->assertNull(City::query()->find(50000), 'Retired city should be hidden from default queries (SoftDeletes on the model).');
    }

    public function test_previously_retired_city_is_restored_when_it_returns_to_the_data(): void
    {
        $this->seed(GeoDataSeeder::class);
        DB::table('cities')->where('id', 1)->update(['deleted_at' => now()->subYear()]);

        $this->seed(GeoDataSeeder::class);

        $this->assertNull(DB::table('cities')->where('id', 1)->value('deleted_at'));
    }
}
