<?php

namespace Tests\Feature\Api;

use App\Models\City;
use App\Models\District;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\ProvinceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Pennant\Feature;
use Tests\TestCase;

class DistrictStatsApiTest extends TestCase
{
    use RefreshDatabase;

    private function createCity(string $nameEn, int $districtId, ?string $postcode): City
    {
        $city = new City;
        $city->district_id = $districtId;
        $city->name_en = $nameEn;
        $city->postcode = $postcode;
        $city->save();

        return $city;
    }

    public function test_returns_404_when_feature_flag_is_disabled_for_existing_district(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);

        $this->getJson('/api/v1/districts/1/stats')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertExactJson([
                'type' => 'about:blank',
                'title' => 'Not Found',
                'status' => 404,
                'detail' => 'Not Found',
                'instance' => '/api/v1/districts/1/stats',
            ]);
    }

    public function test_returns_404_when_feature_flag_is_disabled_for_retired_district(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);

        District::query()->findOrFail(1)->delete();

        $this->getJson('/api/v1/districts/1/stats')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertExactJson([
                'type' => 'about:blank',
                'title' => 'Not Found',
                'status' => 404,
                'detail' => 'Not Found',
                'instance' => '/api/v1/districts/1/stats',
            ]);
    }

    public function test_returns_404_when_feature_flag_is_disabled_for_missing_district(): void
    {
        $this->getJson('/api/v1/districts/999/stats')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertExactJson([
                'type' => 'about:blank',
                'title' => 'Not Found',
                'status' => 404,
                'detail' => 'Not Found',
                'instance' => '/api/v1/districts/999/stats',
            ]);
    }

    public function test_returns_city_and_distinct_non_null_postcode_counts_when_flag_is_active(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);

        $this->createCity('City One', 1, '00100');
        $this->createCity('City Two', 1, '00100');
        $this->createCity('City Three', 1, '00200');
        $this->createCity('City Without Postcode', 1, null);

        $retiredCity = $this->createCity('Retired City', 1, '00300');
        $retiredCity->delete();

        $this->createCity('Other District City', 2, '00400');

        Feature::activate('district-stats');

        $this->getJson('/api/v1/districts/1/stats')
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'district_id' => 1,
                    'city_count' => 4,
                    'postcode_count' => 2,
                ],
            ]);
    }

    public function test_returns_stats_when_flag_is_enabled_via_config(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);
        $this->createCity('Configured City', 1, '10100');

        $this->assertTrue(config()->has('features.district_stats'));
        config(['features.district_stats' => true]);

        $this->getJson('/api/v1/districts/1/stats')
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'district_id' => 1,
                    'city_count' => 1,
                    'postcode_count' => 1,
                ],
            ]);
    }

    public function test_changing_config_after_first_check_takes_effect_on_next_request_with_array_store(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);
        $this->createCity('Toggled City', 1, '10200');

        config(['features.district_stats' => false]);
        $this->getJson('/api/v1/districts/1/stats')->assertNotFound();

        config(['features.district_stats' => true]);
        Feature::flushCache();

        $this->getJson('/api/v1/districts/1/stats')
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'district_id' => 1,
                    'city_count' => 1,
                    'postcode_count' => 1,
                ],
            ]);

        config(['features.district_stats' => false]);
        Feature::flushCache();

        $this->getJson('/api/v1/districts/1/stats')->assertNotFound();
    }

    public function test_returns_zero_counts_for_district_with_no_active_cities(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);

        $retiredCity = $this->createCity('Retired City', 1, '00100');
        $retiredCity->delete();

        Feature::activate('district-stats');

        $this->getJson('/api/v1/districts/1/stats')
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'district_id' => 1,
                    'city_count' => 0,
                    'postcode_count' => 0,
                ],
            ]);
    }

    public function test_returns_410_gone_for_retired_district_when_flag_is_active(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);

        District::query()->findOrFail(1)->delete();
        Feature::activate('district-stats');

        $this->getJson('/api/v1/districts/1/stats')
            ->assertGone()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('detail', 'District 1 has been retired.');
    }

    public function test_returns_404_for_missing_district_when_flag_is_active(): void
    {
        Feature::activate('district-stats');

        $this->getJson('/api/v1/districts/999/stats')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertExactJson([
                'type' => 'about:blank',
                'title' => 'Not Found',
                'status' => 404,
                'detail' => 'District 999 does not exist',
                'instance' => '/api/v1/districts/999/stats',
            ]);
    }

    public function test_returns_404_for_non_numeric_district_id_when_flag_is_active(): void
    {
        Feature::activate('district-stats');

        $this->getJson('/api/v1/districts/abc/stats')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/problem+json');
    }
}
