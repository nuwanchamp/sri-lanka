<?php

namespace Tests\Feature\Api;

use App\Models\City;
use App\Models\District;
use App\Models\Province;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\ProvinceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OpenApiContractTest extends TestCase
{
    use AssertsOpenApiContract;
    use RefreshDatabase;

    public function test_province_index_200_matches_the_contract(): void
    {
        $this->seed(ProvinceSeeder::class);

        $this->assertMatchesOpenApi($this->getJson('/api/v1/provinces')->assertOk());
    }

    public function test_province_show_200_matches_the_contract(): void
    {
        $this->seed(ProvinceSeeder::class);

        $this->assertMatchesOpenApi($this->getJson('/api/v1/provinces/1')->assertOk());
    }

    public function test_province_show_404_matches_the_contract(): void
    {
        $this->assertMatchesOpenApi($this->getJson('/api/v1/provinces/999')->assertNotFound());
    }

    public function test_province_show_410_matches_the_contract(): void
    {
        $this->seed(ProvinceSeeder::class);
        Province::query()->findOrFail(1)->delete();

        $this->assertMatchesOpenApi($this->getJson('/api/v1/provinces/1')->assertGone());
    }

    public function test_districts_by_province_200_matches_the_contract(): void
    {
        $this->seedDistrictData();

        $this->assertMatchesOpenApi($this->getJson('/api/v1/provinces/1/districts')->assertOk());
    }

    public function test_districts_by_province_404_matches_the_contract(): void
    {
        $this->seedDistrictData();

        $this->assertMatchesOpenApi($this->getJson('/api/v1/provinces/999/districts')->assertNotFound());
    }

    public function test_districts_by_province_410_matches_the_contract(): void
    {
        $this->seedDistrictData();
        Province::query()->findOrFail(1)->delete();

        $this->assertMatchesOpenApi($this->getJson('/api/v1/provinces/1/districts')->assertGone());
    }

    public function test_districts_by_province_422_matches_the_contract(): void
    {
        $this->seedDistrictData();

        $this->assertMatchesOpenApi($this->getJson('/api/v1/provinces/1/districts?q%5B%5D=bad')->assertUnprocessable());
    }

    public function test_district_index_200_matches_the_contract(): void
    {
        $this->seedDistrictData();

        $this->assertMatchesOpenApi($this->getJson('/api/v1/districts')->assertOk());
    }

    public function test_district_index_422_matches_the_contract(): void
    {
        $this->assertMatchesOpenApi($this->getJson('/api/v1/districts?province_id=999')->assertUnprocessable());
    }

    public function test_district_show_200_matches_the_contract(): void
    {
        $this->seedDistrictData();

        $this->assertMatchesOpenApi($this->getJson('/api/v1/districts/1')->assertOk());
    }

    public function test_district_show_404_matches_the_contract(): void
    {
        $this->assertMatchesOpenApi($this->getJson('/api/v1/districts/999')->assertNotFound());
    }

    public function test_district_show_410_matches_the_contract(): void
    {
        $this->seedDistrictData();
        District::query()->findOrFail(1)->delete();

        $this->assertMatchesOpenApi($this->getJson('/api/v1/districts/1')->assertGone());
    }

    public function test_city_index_first_and_last_pages_200_match_the_contract(): void
    {
        $this->seedDistrictData();
        $this->createCity('First City', 1);
        $this->createCity('Second City', 1);

        $firstPage = $this->getJson('/api/v1/cities?limit=1')->assertOk();
        $this->assertMatchesOpenApi($firstPage);

        $cursor = $firstPage->json('next_cursor');
        $this->assertIsString($cursor);

        $lastPage = $this->getJson('/api/v1/cities?limit=1&cursor='.urlencode($cursor))->assertOk();
        $this->assertMatchesOpenApi($lastPage);
        $this->assertNull($lastPage->json('next_cursor'));
    }

    public function test_city_index_422_matches_the_contract(): void
    {
        $this->assertMatchesOpenApi($this->getJson('/api/v1/cities?limit=0')->assertUnprocessable());
    }

    public function test_city_show_200_matches_the_contract_with_nullable_fields(): void
    {
        $this->seedDistrictData();
        $city = $this->createCity('Colombo', 1, '00100');

        $response = $this->getJson("/api/v1/cities/{$city->id}")->assertOk();
        $this->assertNull($response->json('data.name_si'));
        $this->assertMatchesOpenApi($response);
    }

    public function test_city_show_404_matches_the_contract(): void
    {
        $this->assertMatchesOpenApi($this->getJson('/api/v1/cities/999')->assertNotFound());
    }

    public function test_city_show_410_matches_the_contract(): void
    {
        $this->seedDistrictData();
        $city = $this->createCity('Retired City', 1);
        $city->delete();

        $this->assertMatchesOpenApi($this->getJson("/api/v1/cities/{$city->id}")->assertGone());
    }

    public function test_nearest_cities_200_matches_the_contract(): void
    {
        $this->seedDistrictData();
        $this->createCity('Colombo', 1, '00100', 6.9, 79.8);

        $this->assertMatchesOpenApi($this->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')->assertOk());
    }

    public function test_nearest_cities_422_matches_the_contract(): void
    {
        $this->assertMatchesOpenApi($this->getJson('/api/v1/cities/nearest?lat=91&lng=79.8')->assertUnprocessable());
    }

    public function test_postal_code_with_cities_200_matches_the_contract(): void
    {
        $this->seedDistrictData();
        $this->createCity('Colombo', 1, '00100');

        $this->assertMatchesOpenApi($this->getJson('/api/v1/postal-codes/00100/cities')->assertOk());
    }

    public function test_postal_code_with_no_active_cities_200_matches_the_contract(): void
    {
        $this->seedDistrictData();
        $city = $this->createCity('Retired City', 1, '00100');
        $city->delete();

        $this->assertMatchesOpenApi($this->getJson('/api/v1/postal-codes/00100/cities')->assertOk());
    }

    public function test_postal_code_404_matches_the_contract(): void
    {
        $this->assertMatchesOpenApi($this->getJson('/api/v1/postal-codes/99999/cities')->assertNotFound());
    }

    private function seedDistrictData(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);
    }

    private function createCity(
        string $nameEn,
        int $districtId,
        string $postcode = '12345',
        ?float $latitude = 6.9,
        ?float $longitude = 79.8,
    ): City {
        $city = new City;
        $city->district_id = $districtId;
        $city->name_en = $nameEn;
        $city->postcode = $postcode;
        $city->latitude = $latitude;
        $city->longitude = $longitude;
        $city->save();

        return $city;
    }
}
