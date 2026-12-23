<?php

namespace Tests\OkfEval;

use App\Models\City;
use App\Models\District;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\ProvinceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Pennant\Feature;
use Tests\TestCase;

/**
 * OKF journey — CI/CD M6 grader (feature flag). Written by the coach, not part of the app suite.
 * Contract: flag `district-stats`, config `features.district_stats` (env FEATURE_DISTRICT_STATS, default false),
 * route GET /api/v1/districts/{district}/stats → {"data": {"district_id", "city_count", "postcode_count"}}.
 */
class M6FeatureFlagTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);
    }

    private function addCity(int $districtId, string $name, string $postcode): void
    {
        $city = new City;
        $city->district_id = $districtId;
        $city->name_en = $name;
        $city->postcode = $postcode;
        $city->latitude = 6.9;
        $city->longitude = 79.9;
        $city->save();
    }

    public function test_flag_is_off_by_default_in_config(): void
    {
        $this->assertFalse(config('features.district_stats'));
        $this->assertFalse(Feature::active('district-stats'));
    }

    public function test_route_is_hidden_with_404_while_the_flag_is_off(): void
    {
        $district = District::query()->firstOrFail();

        $this->getJson("/api/v1/districts/{$district->id}/stats")->assertNotFound();
    }

    public function test_stats_are_returned_when_the_flag_is_on(): void
    {
        [$district, $other] = District::query()->orderBy('id')->take(2)->get()->all();
        $this->addCity($district->id, 'Alpha', '10001');
        $this->addCity($district->id, 'Beta', '10001');
        $this->addCity($district->id, 'Gamma', '10002');
        $this->addCity($other->id, 'Elsewhere', '20001');

        Feature::activate('district-stats');

        $this->getJson("/api/v1/districts/{$district->id}/stats")
            ->assertOk()
            ->assertExactJson(['data' => [
                'district_id' => $district->id,
                'city_count' => 3,
                'postcode_count' => 2,
            ]]);
    }

    public function test_district_without_cities_gives_zero_counts(): void
    {
        $district = District::query()->orderByDesc('id')->firstOrFail();
        Feature::activate('district-stats');

        $this->getJson("/api/v1/districts/{$district->id}/stats")
            ->assertOk()
            ->assertJsonPath('data.city_count', 0)
            ->assertJsonPath('data.postcode_count', 0);
    }

    public function test_unknown_district_is_404_when_the_flag_is_on(): void
    {
        Feature::activate('district-stats');

        $this->getJson('/api/v1/districts/999999/stats')->assertNotFound();
    }
}
