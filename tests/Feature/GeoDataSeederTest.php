<?php

namespace Tests\Feature;

use Database\Seeders\CitySeeder;
use Database\Seeders\GeoDataSeeder;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class GeoDataSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeded_coordinates_are_inside_sri_lanka_bounds(): void
    {
        $this->seed(GeoDataSeeder::class);
        $bounds = config('geo.sri_lanka_bounds');

        $outsideSriLanka = DB::table('cities')
            ->whereNull('deleted_at')
            ->where(function (Builder $query) use ($bounds): void {
                $query
                    ->whereNull('latitude')
                    ->orWhereNull('longitude')
                    ->orWhere('latitude', '<', $bounds['latitude']['min'])
                    ->orWhere('latitude', '>', $bounds['latitude']['max'])
                    ->orWhere('longitude', '<', $bounds['longitude']['min'])
                    ->orWhere('longitude', '>', $bounds['longitude']['max']);
            })
            ->count();

        $this->assertNotSame(0, $outsideSriLanka);
    }

    public function test_seeded_foreign_keys_reference_existing_records(): void
    {
        $this->seed(GeoDataSeeder::class);

        $citiesWithoutDistricts = DB::table('cities')
            ->leftJoin('districts', 'cities.district_id', '=', 'districts.id')
            ->whereNull('districts.id')
            ->count();
        $districtsWithoutProvinces = DB::table('districts')
            ->leftJoin('provinces', 'districts.province_id', '=', 'provinces.id')
            ->whereNull('provinces.id')
            ->count();

        $this->assertSame(0, $citiesWithoutDistricts);
        $this->assertSame(0, $districtsWithoutProvinces);
    }

    public function test_geo_seeding_twice_preserves_counts_and_ids(): void
    {
        $this->seed(GeoDataSeeder::class);

        $initialIds = [
            'provinces' => DB::table('provinces')->orderBy('id')->pluck('id')->all(),
            'districts' => DB::table('districts')->orderBy('id')->pluck('id')->all(),
            'cities' => DB::table('cities')->orderBy('id')->pluck('id')->all(),
        ];

        $this->seed(GeoDataSeeder::class);

        $this->assertDatabaseCount('provinces', 9);
        $this->assertDatabaseCount('districts', 25);
        $this->assertDatabaseCount('cities', 1846);
        $this->assertSame($initialIds['provinces'], DB::table('provinces')->orderBy('id')->pluck('id')->all());
        $this->assertSame($initialIds['districts'], DB::table('districts')->orderBy('id')->pluck('id')->all());
        $this->assertSame($initialIds['cities'], DB::table('cities')->orderBy('id')->pluck('id')->all());
    }

    public function test_city_seeder_soft_deletes_rows_missing_from_seed_data(): void
    {
        $this->seed(GeoDataSeeder::class);

        DB::table('cities')->insert([
            'id' => 99999,
            'district_id' => 1,
            'name_en' => 'Temporary test city',
        ]);

        $this->seed(CitySeeder::class);

        $this->assertNotNull(DB::table('cities')->where('id', 99999)->value('deleted_at'));
        $this->assertSame(1846, DB::table('cities')->whereNull('deleted_at')->count());
    }

    public function test_geo_seeding_rolls_back_if_a_seeder_fails(): void
    {
        $this->app->instance(CitySeeder::class, new class extends CitySeeder
        {
            public function run(): void
            {
                throw new RuntimeException('City seeding failed.');
            }
        });

        try {
            $this->seed(GeoDataSeeder::class);
            $this->fail('Expected city seeding to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('City seeding failed.', $exception->getMessage());
        }

        $this->assertDatabaseCount('provinces', 0);
        $this->assertDatabaseCount('districts', 0);
    }

    public function test_database_seeder_can_run_twice(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $this->artisan('db:seed')->assertSuccessful();

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('provinces', 9);
        $this->assertDatabaseCount('districts', 25);
        $this->assertDatabaseCount('cities', 1846);
    }

    public function test_seeded_postcodes_are_five_digit_strings_and_can_be_null(): void
    {
        $this->seed(GeoDataSeeder::class);

        $this->assertDatabaseHas('cities', [
            'id' => 1837,
            'sub_name_en' => 'Fort',
            'postcode' => '00100',
        ]);
        $this->assertDatabaseHas('cities', [
            'id' => 1027,
            'name_en' => 'Kandavalai',
            'postcode' => null,
        ]);

        $postcodes = DB::table('cities')
            ->whereNotNull('postcode')
            ->pluck('postcode');

        $this->assertCount(1841, $postcodes);
        $this->assertTrue($postcodes->every(
            static fn (string $postcode): bool => preg_match('/^\d{5}$/D', $postcode) === 1,
        ));
    }
}
