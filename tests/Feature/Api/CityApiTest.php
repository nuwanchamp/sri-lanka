<?php

namespace Tests\Feature\Api;

use App\Models\City;
use App\Models\District;
use Database\Seeders\CitySeeder;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\ProvinceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CityApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_city_index_returns_default_compact_page_with_explicit_resource_fields(): void
    {
        $this->seedDistrictData();
        $this->seed(CitySeeder::class);

        $response = $this->getJson('/api/v1/cities');

        $response->assertOk()->assertJsonCount(25, 'data');

        $body = $response->json();
        $this->assertSame(['data', 'next_cursor'], array_keys($body));
        $this->assertIsString($body['next_cursor']);
        $this->assertSame([
            'id',
            'district_id',
            'name_en',
            'name_si',
            'name_ta',
            'postcode',
            'latitude',
            'longitude',
        ], array_keys($body['data'][0]));
        $this->assertIsString($body['data'][0]['postcode']);
    }

    public function test_city_index_rejects_a_limit_greater_than_100(): void
    {
        $this->getJson('/api/v1/cities?limit=500')
            ->assertStatus(422)
            ->assertJsonPath('errors.limit.0', 'The limit field must not be greater than 100.');
    }

    public function test_city_index_accepts_a_limit_of_100(): void
    {
        $this->seedDistrictData();
        $this->seed(CitySeeder::class);

        $this->getJson('/api/v1/cities?limit=100')
            ->assertOk()
            ->assertJsonCount(100, 'data');
    }

    public function test_city_index_rejects_a_limit_of_101(): void
    {
        $this->getJson('/api/v1/cities?limit=101')
            ->assertStatus(422)
            ->assertJsonPath('errors.limit.0', 'The limit field must not be greater than 100.');
    }

    public function test_city_index_rejects_a_limit_of_zero(): void
    {
        $this->getJson('/api/v1/cities?limit=0')
            ->assertStatus(422)
            ->assertJsonPath('errors.limit.0', 'The limit field must be at least 1.');
    }

    public function test_city_index_rejects_an_invalid_cursor(): void
    {
        $this->getJson('/api/v1/cities?cursor=hello')
            ->assertStatus(422)
            ->assertJsonPath('errors.cursor.0', 'The cursor is invalid.');
    }

    public function test_city_index_rejects_a_retired_district_filter(): void
    {
        $this->seedDistrictData();
        $district = District::query()->findOrFail(1);
        $district->delete();

        $this->getJson("/api/v1/cities?district_id={$district->id}")
            ->assertStatus(422)
            ->assertJsonPath('errors.district_id.0', "District {$district->id} has been retired.");
    }

    public function test_city_index_rejects_a_district_that_does_not_exist(): void
    {
        $this->getJson('/api/v1/cities?district_id=999')
            ->assertStatus(422)
            ->assertJsonPath('errors.district_id.0', 'The selected district id is invalid.');
    }

    public function test_city_index_filters_by_district(): void
    {
        $this->seedDistrictData();
        $this->createCity('First City', 1);
        $this->createCity('Second City', 2);

        $this->getJson('/api/v1/cities?district_id=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.district_id', 1);
    }

    public function test_city_index_search_is_case_insensitive_and_starts_with(): void
    {
        $this->seedDistrictData();
        $this->createCity('Kandy', 1);
        $this->createCity('Old Kandy', 1);

        $this->getJson('/api/v1/cities?q=KAN')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name_en', 'Kandy');
    }

    public function test_city_index_search_with_no_matches_returns_empty_data_and_no_cursor(): void
    {
        $this->seedDistrictData();
        $this->seed(CitySeeder::class);

        $this->getJson('/api/v1/cities?q=zzzz')
            ->assertOk()
            ->assertExactJson([
                'data' => [],
                'next_cursor' => null,
            ]);
    }

    public function test_city_index_rejects_a_search_longer_than_255_characters(): void
    {
        $query = str_repeat('a', 256);

        $this->getJson("/api/v1/cities?q={$query}")
            ->assertStatus(422)
            ->assertJsonPath('errors.q.0', 'The q field must not be greater than 255 characters.');
    }

    public function test_city_cursor_pages_with_duplicate_names_without_gaps_or_duplicates(): void
    {
        $this->seedDistrictData();

        $cities = [];
        for ($index = 1; $index <= 5; $index++) {
            $cities[] = $this->createCity('Shared Name', 1);
        }

        $expectedIds = array_map(fn (City $city): int => (int) $city->id, $cities);
        $collectedIds = [];
        $cursor = null;

        for ($page = 0; $page < 10; $page++) {
            $url = '/api/v1/cities?district_id=1&q=Shared&limit=2';
            if ($cursor !== null) {
                $url .= '&cursor='.urlencode($cursor);
            }

            $response = $this->getJson($url)->assertOk();
            $collectedIds = [...$collectedIds, ...array_column($response->json('data'), 'id')];
            $cursor = $response->json('next_cursor');

            if ($cursor === null) {
                break;
            }
        }

        $this->assertNull($cursor);
        $this->assertSame($expectedIds, $collectedIds);
        $this->assertCount(count($expectedIds), array_unique($collectedIds));
    }

    public function test_city_show_returns_only_documented_resource_fields_and_string_postcode(): void
    {
        $this->seedDistrictData();
        $city = $this->createCity('Colombo', 1, '00100');

        $this->getJson("/api/v1/cities/{$city->id}")
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'id' => $city->id,
                    'district_id' => 1,
                    'name_en' => 'Colombo',
                    'name_si' => null,
                    'name_ta' => null,
                    'postcode' => '00100',
                    'latitude' => 6.9271,
                    'longitude' => 79.8612,
                ],
            ]);
    }

    public function test_city_show_returns_410_for_a_retired_city(): void
    {
        $this->seedDistrictData();
        $city = $this->createCity('Retired City', 1);
        $city->delete();

        $this->getJson("/api/v1/cities/{$city->id}")
            ->assertGone()
            ->assertJsonPath('detail', "City {$city->id} has been retired.");
    }

    public function test_city_show_returns_404_for_a_city_that_does_not_exist(): void
    {
        $this->getJson('/api/v1/cities/999')
            ->assertNotFound()
            ->assertJsonPath('detail', 'City 999 does not exist');
    }

    public function test_nearest_cities_are_ordered_by_distance_and_include_distance_km(): void
    {
        $this->seedDistrictData();
        $closestCity = $this->createCity('Closest City', 1, '10000', 6.9, 79.81);
        $middleCity = $this->createCity('Middle City', 1, '10001', 6.9, 79.82);
        $furthestCity = $this->createCity('Furthest City', 1, '10002', 6.9, 79.85);

        $response = $this->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $this->assertSame(
            [$closestCity->id, $middleCity->id, $furthestCity->id],
            array_column($response->json('data'), 'id'),
        );
        $this->assertArrayHasKey('distance_km', $response->json('data.0'));
        $this->assertIsFloat($response->json('data.0.distance_km'));
    }

    public function test_nearest_city_distance_matches_a_known_latitude_offset(): void
    {
        $this->seedDistrictData();
        $this->createCity('North City', 1, '10000', 7.0, 79.8);

        $response = $this->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
            ->assertOk();

        $this->assertEqualsWithDelta(11.12, $response->json('data.0.distance_km'), 0.01);
        $this->assertSame(11.119, $response->json('data.0.distance_km'));
    }

    public function test_nearest_cities_exclude_retired_cities_even_when_closer(): void
    {
        $this->seedDistrictData();
        $retiredCity = $this->createCity('Retired Near City', 1, '10000', 6.9, 79.8);
        $retiredCity->delete();
        $activeCity = $this->createCity('Active Far City', 1, '10001', 6.9, 79.9);

        $response = $this->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->assertSame([$activeCity->id], array_column($response->json('data'), 'id'));
        $this->assertNotContains($retiredCity->id, array_column($response->json('data'), 'id'));
    }

    public function test_nearest_cities_respect_the_requested_limit(): void
    {
        $this->seedDistrictData();
        for ($index = 1; $index <= 4; $index++) {
            $this->createCity("City {$index}", 1, '10000', 6.9, 79.8 + ($index / 100));
        }

        $this->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8&limit=2')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_nearest_cities_accept_the_maximum_limit_of_twenty(): void
    {
        $this->seedDistrictData();
        for ($index = 1; $index <= 21; $index++) {
            $this->createCity("City {$index}", 1, '10000', 6.9, 79.8 + ($index / 100));
        }

        $this->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8&limit=20')
            ->assertOk()
            ->assertJsonCount(20, 'data');
    }

    public function test_nearest_cities_default_to_a_limit_of_five(): void
    {
        $this->seedDistrictData();
        for ($index = 1; $index <= 6; $index++) {
            $this->createCity("City {$index}", 1, '10000', 6.9, 79.8 + ($index / 100));
        }

        $this->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
            ->assertOk()
            ->assertJsonCount(5, 'data');
    }

    public function test_nearest_cities_exclude_cities_with_null_coordinates(): void
    {
        $this->seedDistrictData();
        $city = $this->createCity('Located City', 1, '10000', 6.9, 79.8);
        $this->createCity('Missing Latitude', 1, '10001', null, 79.8);
        $this->createCity('Missing Longitude', 1, '10002', 6.9, null);

        $response = $this->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->assertSame([$city->id], array_column($response->json('data'), 'id'));
    }

    public function test_nearest_cities_reject_a_missing_latitude(): void
    {
        $this->getJson('/api/v1/cities/nearest?lng=79.8')
            ->assertStatus(422)
            ->assertJsonPath('errors.lat.0', 'The lat field is required.');
    }

    public function test_nearest_cities_reject_a_missing_longitude(): void
    {
        $this->getJson('/api/v1/cities/nearest?lat=6.9')
            ->assertStatus(422)
            ->assertJsonPath('errors.lng.0', 'The lng field is required.');
    }

    public function test_nearest_cities_reject_non_numeric_coordinates(): void
    {
        $this->getJson('/api/v1/cities/nearest?lat=abc&lng=abc')
            ->assertStatus(422)
            ->assertJsonPath('errors.lat', ['The lat field must be a number.'])
            ->assertJsonPath('errors.lng', ['The lng field must be a number.']);
    }

    public function test_nearest_cities_accept_the_southern_latitude_boundary(): void
    {
        $this->getJson('/api/v1/cities/nearest?lat=5.9&lng=79.8')
            ->assertOk();
    }

    public function test_nearest_cities_reject_latitude_just_outside_sri_lanka(): void
    {
        $this->getJson('/api/v1/cities/nearest?lat=5.89&lng=79.8')
            ->assertStatus(422);
    }

    public function test_nearest_cities_reject_latitude_of_ninety_one_degrees(): void
    {
        $this->getJson('/api/v1/cities/nearest?lat=91&lng=79.8')
            ->assertStatus(422);
    }

    public function test_nearest_cities_reject_coordinates_for_london(): void
    {
        $this->getJson('/api/v1/cities/nearest?lat=51.5&lng=-0.1')
            ->assertStatus(422);
    }

    public function test_nearest_cities_reject_swapped_colombo_coordinates(): void
    {
        $this->getJson('/api/v1/cities/nearest?lat=79.86&lng=6.93')
            ->assertStatus(422);
    }

    public function test_nearest_cities_reject_a_limit_greater_than_twenty(): void
    {
        $this->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8&limit=21')
            ->assertStatus(422);
    }

    public function test_nearest_cities_reject_a_limit_of_zero(): void
    {
        $this->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8&limit=0')
            ->assertStatus(422);
    }

    public function test_nearest_path_does_not_resolve_to_the_city_show_route(): void
    {
        $this->seedDistrictData();
        $city = $this->createCity('Nearest City', 1, '10000', 6.9, 79.8);

        $this->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
            ->assertOk()
            ->assertJsonPath('data.0.id', $city->id);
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
        ?float $latitude = 6.9271,
        ?float $longitude = 79.8612,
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
