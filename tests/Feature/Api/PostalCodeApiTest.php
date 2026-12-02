<?php

namespace Tests\Feature\Api;

use App\Models\City;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\ProvinceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PostalCodeApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_will_show_relevant_cities_when_provided_with_a_postal_code(): void
    {
        $this->seedDistrictData();
        $city = $this->createCity('Kadawatha', '11850');

        $this->getJson('/api/v1/postal-codes/11850/cities')
            ->assertOk()
            ->assertJsonPath('data.code', '11850')
            ->assertJsonPath('data.cities.0.id', $city->id)
            ->assertJsonPath('data.cities.0.name_en', 'Kadawatha');
    }

    public function test_returns_404_for_a_non_existing_postal_code(): void
    {
        $response = $this->getJson('/api/v1/postal-codes/99999/cities');

        $response->assertNotFound()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('detail', 'Postal code 99999 does not exist');
    }

    public function test_returns_all_cities_for_a_postal_code_in_id_order(): void
    {
        $this->seedDistrictData();
        $firstCity = $this->createCity('First City', '11850');
        $secondCity = $this->createCity('Second City', '11850');

        $response = $this->getJson('/api/v1/postal-codes/11850/cities')
            ->assertOk()
            ->assertJsonPath('data.code', '11850')
            ->assertJsonCount(2, 'data.cities');

        $this->assertSame(
            [$firstCity->id, $secondCity->id],
            array_column($response->json('data.cities'), 'id'),
        );
    }

    public function test_returns_404_for_a_short_postal_code_path(): void
    {
        $this->getJson('/api/v1/postal-codes/123/cities')
            ->assertNotFound()
            ->assertJsonPath('detail', 'The route api/v1/postal-codes/123/cities could not be found.');
    }

    public function test_returns_404_for_a_non_numeric_postal_code_path(): void
    {
        $this->getJson('/api/v1/postal-codes/abc/cities')
            ->assertNotFound()
            ->assertJsonPath('detail', 'The route api/v1/postal-codes/abc/cities could not be found.');
    }

    public function test_does_not_include_retired_cities_for_a_postal_code(): void
    {
        $this->seedDistrictData();
        $city = $this->createCity('Retired City', '10100');
        $city->delete();

        $this->getJson('/api/v1/postal-codes/10100/cities')
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'code' => '10100',
                    'cities' => [],
                ],
            ]);
    }

    public function test_preserves_leading_zeroes_in_a_postal_code(): void
    {
        $this->seedDistrictData();
        $city = $this->createCity('Colombo 1', '00100');

        $this->getJson('/api/v1/postal-codes/00100/cities')
            ->assertOk()
            ->assertJsonPath('data.code', '00100')
            ->assertJsonPath('data.cities.0.id', $city->id)
            ->assertJsonPath('data.cities.0.postcode', '00100');
    }

    private function seedDistrictData(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);
    }

    private function createCity(string $nameEn, string $postcode): City
    {
        $city = new City;
        $city->district_id = 5;
        $city->name_en = $nameEn;
        $city->postcode = $postcode;
        $city->latitude = 6.9271;
        $city->longitude = 79.8612;
        $city->save();

        return $city;
    }
}
