<?php

use App\Models\City;
use App\Models\District;
use Database\Seeders\CitySeeder;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\ProvinceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

trait CityApiTestHelpers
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

uses(RefreshDatabase::class, CityApiTestHelpers::class);

test('city index returns default compact page with explicit resource fields', function (): void {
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
});

test('city index rejects a limit greater than 100', function (): void {
    $this->getJson('/api/v1/cities?limit=500')
        ->assertStatus(422)
        ->assertJsonPath('errors.limit.0', 'The limit field must not be greater than 100.');
});

test('city index accepts a limit of 100', function (): void {
    $this->seedDistrictData();
    $this->seed(CitySeeder::class);

    $this->getJson('/api/v1/cities?limit=100')
        ->assertOk()
        ->assertJsonCount(100, 'data');
});

test('city index rejects a limit of 101', function (): void {
    $this->getJson('/api/v1/cities?limit=101')
        ->assertStatus(422)
        ->assertJsonPath('errors.limit.0', 'The limit field must not be greater than 100.');
});

test('city index rejects a limit of zero', function (): void {
    $this->getJson('/api/v1/cities?limit=0')
        ->assertStatus(422)
        ->assertJsonPath('errors.limit.0', 'The limit field must be at least 1.');
});

test('city index rejects an invalid cursor', function (): void {
    $this->getJson('/api/v1/cities?cursor=hello')
        ->assertStatus(422)
        ->assertJsonPath('errors.cursor.0', 'The cursor is invalid.');
});

test('city index rejects a retired district filter', function (): void {
    $this->seedDistrictData();
    $district = District::query()->findOrFail(1);
    $district->delete();

    $this->getJson("/api/v1/cities?district_id={$district->id}")
        ->assertStatus(422)
        ->assertJsonPath('errors.district_id.0', "District {$district->id} has been retired.");
});

test('city index rejects a district that does not exist', function (): void {
    $this->getJson('/api/v1/cities?district_id=999')
        ->assertStatus(422)
        ->assertJsonPath('errors.district_id.0', 'The selected district id is invalid.');
});

test('city index filters by district', function (): void {
    $this->seedDistrictData();
    $this->createCity('First City', 1);
    $this->createCity('Second City', 2);

    $this->getJson('/api/v1/cities?district_id=1')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.district_id', 1);
});

test('city index search is case insensitive and starts with', function (): void {
    $this->seedDistrictData();
    $this->createCity('Kandy', 1);
    $this->createCity('Old Kandy', 1);

    $this->getJson('/api/v1/cities?q=KAN')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name_en', 'Kandy');
});

test('city index search with no matches returns empty data and no cursor', function (): void {
    $this->seedDistrictData();
    $this->seed(CitySeeder::class);

    $this->getJson('/api/v1/cities?q=zzzz')
        ->assertOk()
        ->assertExactJson([
            'data' => [],
            'next_cursor' => null,
        ]);
});

test('city index rejects a search longer than 255 characters', function (): void {
    $query = str_repeat('a', 256);

    $this->getJson("/api/v1/cities?q={$query}")
        ->assertStatus(422)
        ->assertJsonPath('errors.q.0', 'The q field must not be greater than 255 characters.');
});

test('city cursor pages with duplicate names without gaps or duplicates', function (): void {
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
});

test('city show returns only documented resource fields and string postcode', function (): void {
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
});

test('city show returns 410 for a retired city', function (): void {
    $this->seedDistrictData();
    $city = $this->createCity('Retired City', 1);
    $city->delete();

    $this->getJson("/api/v1/cities/{$city->id}")
        ->assertGone()
        ->assertJsonPath('detail', "City {$city->id} has been retired.");
});

test('city show returns 404 for a city that does not exist', function (): void {
    $this->getJson('/api/v1/cities/999')
        ->assertNotFound()
        ->assertJsonPath('detail', 'City 999 does not exist');
});

test('nearest cities are ordered by distance and include distance km', function (): void {
    $this->seedDistrictData();
    $closestCity = $this->createCity('Closest City', 1, '10000', 6.9, 79.81);
    $middleCity = $this->createCity('Middle City', 1, '10001', 6.9, 79.82);
    $furthestCity = $this->createCity('Furthest City', 1, '10002', 6.9, 79.85);

    $response = $this->withApiKey()->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
        ->assertOk()
        ->assertJsonCount(3, 'data');

    $this->assertSame(
        [$closestCity->id, $middleCity->id, $furthestCity->id],
        array_column($response->json('data'), 'id'),
    );
    $this->assertArrayHasKey('distance_km', $response->json('data.0'));
    $this->assertIsFloat($response->json('data.0.distance_km'));
});

test('nearest city distance matches a known latitude offset', function (): void {
    $this->seedDistrictData();
    $this->createCity('North City', 1, '10000', 7.0, 79.8);

    $response = $this->withApiKey()->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
        ->assertOk();

    $this->assertEqualsWithDelta(11.12, $response->json('data.0.distance_km'), 0.01);
    $this->assertSame(11.119, $response->json('data.0.distance_km'));
});

test('nearest cities exclude retired cities even when closer', function (): void {
    $this->seedDistrictData();
    $retiredCity = $this->createCity('Retired Near City', 1, '10000', 6.9, 79.8);
    $retiredCity->delete();
    $activeCity = $this->createCity('Active Far City', 1, '10001', 6.9, 79.9);

    $response = $this->withApiKey()->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->assertSame([$activeCity->id], array_column($response->json('data'), 'id'));
    $this->assertNotContains($retiredCity->id, array_column($response->json('data'), 'id'));
});

test('nearest cities respect the requested limit', function (): void {
    $this->seedDistrictData();
    for ($index = 1; $index <= 4; $index++) {
        $this->createCity("City {$index}", 1, '10000', 6.9, 79.8 + ($index / 100));
    }

    $this->withApiKey()->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8&limit=2')
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

test('nearest cities accept the maximum limit of twenty', function (): void {
    $this->seedDistrictData();
    for ($index = 1; $index <= 21; $index++) {
        $this->createCity("City {$index}", 1, '10000', 6.9, 79.8 + ($index / 100));
    }

    $this->withApiKey()->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8&limit=20')
        ->assertOk()
        ->assertJsonCount(20, 'data');
});

test('nearest cities default to a limit of five', function (): void {
    $this->seedDistrictData();
    for ($index = 1; $index <= 6; $index++) {
        $this->createCity("City {$index}", 1, '10000', 6.9, 79.8 + ($index / 100));
    }

    $this->withApiKey()->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
        ->assertOk()
        ->assertJsonCount(5, 'data');
});

test('nearest cities exclude cities with null coordinates', function (): void {
    $this->seedDistrictData();
    $city = $this->createCity('Located City', 1, '10000', 6.9, 79.8);
    $this->createCity('Missing Latitude', 1, '10001', null, 79.8);
    $this->createCity('Missing Longitude', 1, '10002', 6.9, null);

    $response = $this->withApiKey()->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->assertSame([$city->id], array_column($response->json('data'), 'id'));
});

test('nearest cities reject a missing latitude', function (): void {
    $this->withApiKey()->getJson('/api/v1/cities/nearest?lng=79.8')
        ->assertStatus(422)
        ->assertJsonPath('errors.lat.0', 'The lat field is required.');
});

test('nearest cities reject a missing longitude', function (): void {
    $this->withApiKey()->getJson('/api/v1/cities/nearest?lat=6.9')
        ->assertStatus(422)
        ->assertJsonPath('errors.lng.0', 'The lng field is required.');
});

test('nearest cities reject non numeric coordinates', function (): void {
    $this->withApiKey()->getJson('/api/v1/cities/nearest?lat=abc&lng=abc')
        ->assertStatus(422)
        ->assertJsonPath('errors.lat', ['The lat field must be a number.'])
        ->assertJsonPath('errors.lng', ['The lng field must be a number.']);
});

test('nearest cities accept the southern latitude boundary', function (): void {
    $this->withApiKey()->getJson('/api/v1/cities/nearest?lat=5.9&lng=79.8')
        ->assertOk();
});

test('nearest cities reject latitude just outside sri lanka', function (): void {
    $this->withApiKey()->getJson('/api/v1/cities/nearest?lat=5.89&lng=79.8')
        ->assertStatus(422);
});

test('nearest cities reject latitude of ninety one degrees', function (): void {
    $this->withApiKey()->getJson('/api/v1/cities/nearest?lat=91&lng=79.8')
        ->assertStatus(422);
});

test('nearest cities reject coordinates for london', function (): void {
    $this->withApiKey()->getJson('/api/v1/cities/nearest?lat=51.5&lng=-0.1')
        ->assertStatus(422);
});

test('nearest cities reject swapped colombo coordinates', function (): void {
    $this->withApiKey()->getJson('/api/v1/cities/nearest?lat=79.86&lng=6.93')
        ->assertStatus(422);
});

test('nearest cities reject a limit greater than twenty', function (): void {
    $this->withApiKey()->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8&limit=21')
        ->assertStatus(422);
});

test('nearest cities reject a limit of zero', function (): void {
    $this->withApiKey()->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8&limit=0')
        ->assertStatus(422);
});

test('nearest path does not resolve to the city show route', function (): void {
    $this->seedDistrictData();
    $city = $this->createCity('Nearest City', 1, '10000', 6.9, 79.8);

    $this->withApiKey()->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
        ->assertOk()
        ->assertJsonPath('data.0.id', $city->id);
});
