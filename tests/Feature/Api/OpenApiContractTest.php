<?php

use App\Models\City;
use App\Models\District;
use App\Models\Province;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\ProvinceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Pennant\Feature;
use Tests\Feature\Api\AssertsOpenApiContract;

trait OpenApiContractTestHelpers
{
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

uses(RefreshDatabase::class, OpenApiContractTestHelpers::class, AssertsOpenApiContract::class);

test('province index 200 matches the contract', function (): void {
    $this->seed(ProvinceSeeder::class);

    $this->assertMatchesOpenApi($this->getJson('/api/v1/provinces')->assertOk());
});

test('province index 429 matches the contract', function (): void {
    config(['geo.rate_limits.public_per_minute' => 1]);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.40']);

    $this->getJson('/api/v1/provinces')->assertOk();
    $response = $this->getJson('/api/v1/provinces')->assertTooManyRequests();

    $this->assertMatchesOpenApi($response);
});

test('province show 200 matches the contract', function (): void {
    $this->seed(ProvinceSeeder::class);

    $this->assertMatchesOpenApi($this->getJson('/api/v1/provinces/1')->assertOk());
});

test('province show 404 matches the contract', function (): void {
    $this->assertMatchesOpenApi($this->getJson('/api/v1/provinces/999')->assertNotFound());
});

test('province show 410 matches the contract', function (): void {
    $this->seed(ProvinceSeeder::class);
    Province::query()->findOrFail(1)->delete();

    $this->assertMatchesOpenApi($this->getJson('/api/v1/provinces/1')->assertGone());
});

test('districts by province 200 matches the contract', function (): void {
    $this->seedDistrictData();

    $this->assertMatchesOpenApi($this->getJson('/api/v1/provinces/1/districts')->assertOk());
});

test('districts by province 404 matches the contract', function (): void {
    $this->seedDistrictData();

    $this->assertMatchesOpenApi($this->getJson('/api/v1/provinces/999/districts')->assertNotFound());
});

test('districts by province 410 matches the contract', function (): void {
    $this->seedDistrictData();
    Province::query()->findOrFail(1)->delete();

    $this->assertMatchesOpenApi($this->getJson('/api/v1/provinces/1/districts')->assertGone());
});

test('districts by province 422 matches the contract', function (): void {
    $this->seedDistrictData();

    $this->assertMatchesOpenApi($this->getJson('/api/v1/provinces/1/districts?q%5B%5D=bad')->assertUnprocessable());
});

test('district index 200 matches the contract', function (): void {
    $this->seedDistrictData();

    $this->assertMatchesOpenApi($this->getJson('/api/v1/districts')->assertOk());
});

test('district index 422 matches the contract', function (): void {
    $this->assertMatchesOpenApi($this->getJson('/api/v1/districts?province_id=999')->assertUnprocessable());
});

test('district show 200 matches the contract', function (): void {
    $this->seedDistrictData();

    $this->assertMatchesOpenApi($this->getJson('/api/v1/districts/1')->assertOk());
});

test('district show 404 matches the contract', function (): void {
    $this->assertMatchesOpenApi($this->getJson('/api/v1/districts/999')->assertNotFound());
});

test('district show 410 matches the contract', function (): void {
    $this->seedDistrictData();
    District::query()->findOrFail(1)->delete();

    $this->assertMatchesOpenApi($this->getJson('/api/v1/districts/1')->assertGone());
});

test('district stats 200 matches the contract', function (): void {
    $this->seedDistrictData();
    $this->createCity('Colombo', 1, '00100');
    Feature::activate('district-stats');

    $this->assertMatchesOpenApi($this->getJson('/api/v1/districts/1/stats')->assertOk());
});

test('district stats 404 matches the contract when feature flag is inactive', function (): void {
    $this->seedDistrictData();

    $this->assertMatchesOpenApi($this->getJson('/api/v1/districts/1/stats')->assertNotFound());
});

test('district stats 404 matches the contract when district is missing', function (): void {
    Feature::activate('district-stats');

    $this->assertMatchesOpenApi($this->getJson('/api/v1/districts/999/stats')->assertNotFound());
});

test('district stats 410 matches the contract', function (): void {
    $this->seedDistrictData();
    District::query()->findOrFail(1)->delete();
    Feature::activate('district-stats');

    $this->assertMatchesOpenApi($this->getJson('/api/v1/districts/1/stats')->assertGone());
});

test('city index first and last pages 200 match the contract', function (): void {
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
});

test('city index 422 matches the contract', function (): void {
    $this->assertMatchesOpenApi($this->getJson('/api/v1/cities?limit=0')->assertUnprocessable());
});

test('city show 200 matches the contract with nullable fields', function (): void {
    $this->seedDistrictData();
    $city = $this->createCity('Colombo', 1, '00100');

    $response = $this->getJson("/api/v1/cities/{$city->id}")->assertOk();
    $this->assertNull($response->json('data.name_si'));
    $this->assertMatchesOpenApi($response);
});

test('city show 404 matches the contract', function (): void {
    $this->assertMatchesOpenApi($this->getJson('/api/v1/cities/999')->assertNotFound());
});

test('city show 410 matches the contract', function (): void {
    $this->seedDistrictData();
    $city = $this->createCity('Retired City', 1);
    $city->delete();

    $this->assertMatchesOpenApi($this->getJson("/api/v1/cities/{$city->id}")->assertGone());
});

test('nearest cities 200 matches the contract', function (): void {
    $this->seedDistrictData();
    $this->createCity('Colombo', 1, '00100', 6.9, 79.8);

    $this->assertMatchesOpenApi($this->withApiKey()->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')->assertOk());
});

test('nearest cities 422 matches the contract', function (): void {
    $this->assertMatchesOpenApi($this->withApiKey()->getJson('/api/v1/cities/nearest?lat=91&lng=79.8')->assertUnprocessable());
});

test('postal code with cities 200 matches the contract', function (): void {
    $this->seedDistrictData();
    $this->createCity('Colombo', 1, '00100');

    $this->assertMatchesOpenApi($this->getJson('/api/v1/postal-codes/00100/cities')->assertOk());
});

test('postal code with no active cities 200 matches the contract', function (): void {
    $this->seedDistrictData();
    $city = $this->createCity('Retired City', 1, '00100');
    $city->delete();

    $this->assertMatchesOpenApi($this->getJson('/api/v1/postal-codes/00100/cities')->assertOk());
});

test('postal code 404 matches the contract', function (): void {
    $this->assertMatchesOpenApi($this->getJson('/api/v1/postal-codes/99999/cities')->assertNotFound());
});
