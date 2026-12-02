<?php

namespace Tests\Feature\Api;

use App\Models\Province;
use Database\Seeders\ProvinceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\Fluent\AssertableJson;
use Tests\TestCase;

class ProvinceApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_province_index_returns_province_resources(): void
    {
        $this->seed(ProvinceSeeder::class);

        $response = $this->getJson('/api/v1/provinces');

        $response
            ->assertOk()
            ->assertJson(fn (AssertableJson $json) => $json->has('data', 9)
                ->has('data', fn (AssertableJson $json) => $json->each(fn (AssertableJson $province) => $province->whereType('id', 'integer')
                    ->whereType('name_en', 'string')
                    ->whereType('name_si', ['string', 'null'])
                    ->whereType('name_ta', ['string', 'null'])
                )
                )
            )
            ->assertJsonPath('data.0.name_en', 'Western');
    }

    public function test_province_index_excludes_soft_deleted_provinces(): void
    {
        $this->seed(ProvinceSeeder::class);
        Province::query()->whereKey(3)->delete();

        $this->getJson('/api/v1/provinces')
            ->assertOk()
            ->assertJsonCount(8, 'data')
            ->assertJsonMissing(['id' => 3]);
    }

    public function test_province_get_by_id(): void
    {
        $this->seed(ProvinceSeeder::class);

        $response = $this->getJson('/api/v1/provinces/4');

        $response
            ->assertOk()
            ->assertJson(fn (AssertableJson $json) => $json->has(
                'data',
                fn (AssertableJson $province) => $province
                    ->whereType('id', 'integer')
                    ->where('id', 4)
                    ->where('name_en', 'North Western')
                    ->whereType('name_si', ['string', 'null'])
                    ->whereType('name_ta', ['string', 'null']),
            ));
    }

    public function test_province_show_returns_null_for_missing_localized_names(): void
    {
        $provinceModel = new Province;
        $provinceModel->name_en = 'Test Province';
        $provinceModel->name_si = null;
        $provinceModel->name_ta = null;
        $provinceModel->save();

        $response = $this->getJson("/api/v1/provinces/{$provinceModel->id}");

        $response
            ->assertOk()
            ->assertJson(fn (AssertableJson $json) => $json->has(
                'data',
                fn (AssertableJson $province) => $province
                    ->whereType('id', 'integer')
                    ->where('id', $provinceModel->id)
                    ->where('name_en', 'Test Province')
                    ->whereType('name_si', ['string', 'null'])
                    ->whereType('name_ta', ['string', 'null'])
                    ->where('name_si', null)
                    ->where('name_ta', null),
            ));
    }

    public function test_province_get_by_id_not_found(): void
    {
        $this->seed(ProvinceSeeder::class);

        $this->getJson('/api/v1/provinces/999')
            ->assertNotFound()
            ->assertExactJson([
                'type' => 'about:blank',
                'title' => 'Not Found',
                'status' => 404,
                'detail' => 'Province 999 does not exist',
                'instance' => '/api/v1/provinces/999',
            ]);
    }
}
