<?php

namespace Tests\Feature\Api;

use App\Models\District;
use App\Models\Province;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\ProvinceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\Fluent\AssertableJson;
use Tests\TestCase;

class DistrictApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_get_districts(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);
        $response = $this->get('api/v1/districts');
        $response->assertStatus(200)
            ->assertJson(fn (AssertableJson $json) => $json->has('data', 25)->has('data', fn (AssertableJson $json) => $json->each(fn (AssertableJson $district) => $district->whereType('id', 'integer')
                ->whereType('name_en', 'string')
                ->whereType('province_id', 'integer')
                ->whereType('name_si', 'string|null')
                ->whereType('name_ta', 'string|null')
            )));
        $response->assertJsonPath('data.0.id', 1)
            ->assertJsonPath('data.24.id', 25);
    }

    public function test_get_districts_with_related_to_province(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);

        $this->getJson('/api/v1/provinces/1/districts')
            ->assertOk()
            ->assertJson(fn (AssertableJson $json) => $json->has('data', 3)
                ->has('data', fn (AssertableJson $json) => $json->each(fn (AssertableJson $district) => $district->whereType('id', 'integer')
                    ->whereType('name_en', 'string')
                    ->whereType('province_id', 'integer')
                    ->where('province_id', 1)
                    ->whereType('name_si', 'string|null')
                    ->whereType('name_ta', 'string|null')
                )));
    }

    public function test_get_districts_with_related_to_province_alias_uri(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);
        $response = $this->getJson('/api/v1/districts?province_id=8');
        $response->assertOk()
            ->assertJson(fn (AssertableJson $json) => $json->has('data', 2)
                ->has('data', fn (AssertableJson $json) => $json->each(fn (AssertableJson $district) => $district->whereType('id', 'integer')
                    ->whereType('name_en', 'string')
                    ->whereType('province_id', 'integer')
                    ->where('province_id', 8)
                    ->whereType('name_si', 'string|null')
                    ->whereType('name_ta', 'string|null')
                )));
    }

    public function test_retired_province_query_returns_422(): void
    {
        $province = new Province;
        $province->name_en = 'Retired Province';
        $province->save();
        $province->delete();

        $this->getJson("/api/v1/districts?province_id={$province->id}")
            ->assertStatus(422)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('title', 'Unprocessable Content')
            ->assertJsonPath('errors.province_id.0', "Province {$province->id} has been retired.");
    }

    public function test_nonexistent_province_query_returns_422_with_invalid_message(): void
    {
        $this->getJson('/api/v1/districts?province_id=999')
            ->assertStatus(422)
            ->assertJsonPath('errors.province_id.0', 'The selected province id is invalid.');
    }

    public function test_district_search_gives_correct_response(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);
        $response = $this->get('api/v1/districts/1');
        $response->assertStatus(200)
            ->assertJson(fn (AssertableJson $json) => $json->has('data', 5)->has('data', fn (AssertableJson $district) => $district->whereType('id', 'integer')
                ->whereType('name_en', 'string')
                ->where('name_en', 'Ampara')
                ->whereType('province_id', 'integer')
                ->whereType('name_si', 'string|null')
                ->whereType('name_ta', 'string|null')
            ));
    }

    public function test_gives_validation_error_if_province_doesnt_exist(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);
        $response = $this->get('api/v1/provinces/999/districts');

        $response->assertStatus(404)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertExactJson([
                'type' => 'about:blank',
                'title' => 'Not Found',
                'status' => 404,
                'detail' => 'Province 999 does not exist',
                'instance' => '/api/v1/provinces/999/districts',
            ]);
    }

    public function test_gives_validation_error_if_province_is_out_of_range(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);

        $response = $this->getJson('/api/v1/districts?province_id=0');
        $response->assertStatus(422)->assertHeader('Content-Type', 'application/problem+json');
    }

    public function test_gives_validation_error_if_province_is_malformed(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);

        $response = $this->getJson('/api/v1/districts?province_id=a34');
        $response->assertStatus(422)->assertHeader('Content-Type', 'application/problem+json');
    }

    public function test_gives_validation_error_if_province_is_malformed_with_a_number(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);

        $response = $this->getJson('/api/v1/districts?province_id=3gd');
        $response->assertStatus(422)->assertHeader('Content-Type', 'application/problem+json');
    }

    public function test_gives_validation_error_if_province_is_malformed_in_alias(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);

        $response = $this->getJson('/api/v1/provinces/2fg/districts');
        $response->assertStatus(404)->assertHeader('Content-Type', 'application/problem+json');
    }

    public function test_gives_validation_error_if_province_is_out_of_range_alias(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);

        $response = $this->getJson('/api/v1/provinces/999/districts');
        $response->assertStatus(404)->assertHeader('Content-Type', 'application/problem+json');
    }

    public function test_gives_validation_error_if_province_is_out_of_range_alias2(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);

        $response = $this->getJson('/api/v1/provinces/0/districts');
        $response->assertStatus(404)->assertHeader('Content-Type', 'application/problem+json');
    }

    public function test_gives_o_k_response_for_query_parameters(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);

        $response = $this->getJson('/api/v1/districts?q=an');
        $response->assertOk()->assertJsonCount(1, 'data');

    }

    public function test_district_search_with_no_matches_returns_empty_array(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);

        $this->getJson('/api/v1/districts?province_id=1&q=zzz')
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }

    public function test_district_search_is_case_insensitive(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);

        $this->getJson('/api/v1/districts?q=KAN')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name_en', 'Kandy');
    }

    public function test_district_search_rejects_a_non_string_query(): void
    {
        $this->getJson('/api/v1/districts?q[]=an')
            ->assertStatus(422)
            ->assertJsonPath('errors.q.0', 'The q field must be a string.');
    }

    public function test_district_search_rejects_a_query_longer_than_255_characters(): void
    {
        $query = str_repeat('a', 256);

        $this->getJson("/api/v1/districts?q={$query}")
            ->assertStatus(422)
            ->assertJsonPath('errors.q.0', 'The q field must not be greater than 255 characters.');
    }

    public function test_will_give_410_gone_response_if_district_has_been_deleted(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);

        $DeleteableDistrict = new District;
        $DeleteableDistrict->name_en = 'Deletable District';
        $DeleteableDistrict->province_id = 1;
        $DeleteableDistrict->save();

        $response = $this->getJson('/api/v1/districts');
        $response->assertJsonCount(26, 'data');

        $DeleteableDistrict->delete();
        $response = $this->getJson("/api/v1/districts/{$DeleteableDistrict->id}");
        $response->assertGone()
            ->assertJsonPath('detail', "District {$DeleteableDistrict->id} has been retired.");
    }

    public function test_will_give_410_gone_if_the_related_province_has_been_deleted(): void
    {
        $this->seed(ProvinceSeeder::class);
        $this->seed(DistrictSeeder::class);

        $deletableProvince = new Province;
        $deletableProvince->name_en = 'Deletable Province';
        $deletableProvince->save();

        $DeleteableDistrict = new District;
        $DeleteableDistrict->name_en = 'Deletable District';
        $DeleteableDistrict->province_id = $deletableProvince->id;
        $DeleteableDistrict->save();
        $deletableProvince->delete();

        $response = $this->getjson("/api/v1/provinces/{$deletableProvince->id}/districts");
        $response->assertGone()
            ->assertJsonPath('detail', "Province {$deletableProvince->id} has been retired.");
    }
}
