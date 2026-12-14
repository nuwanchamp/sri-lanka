<?php

namespace Tests\Feature\Api;

use App\Http\Controllers\Api\V1\ProvinceController;
use App\Http\Resources\Api\V1\ProvinceResource;
use App\Models\Province;
use Database\Seeders\ProvinceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProblemDetailsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A basic feature test example.
     */
    public function test_problem_details_are_returned_for_not_found_resources(): void
    {
        $this->seed(ProvinceSeeder::class);
        $response = $this->getJson('/api/v1/provinces/999');

        $response->assertNotFound()
            ->assertExactJson([
                'type' => 'about:blank',
                'title' => 'Not Found',
                'status' => 404,
                'detail' => 'Province 999 does not exist',
                'instance' => '/api/v1/provinces/999',
            ]);
    }

    public function test_problem_details_are_returned_gone_resources(): void
    {
        $this->seed(ProvinceSeeder::class);

        $provinceModel = new Province;
        $provinceModel->name_en = 'Test Province';
        $provinceModel->name_si = null;
        $provinceModel->name_ta = null;
        $provinceModel->save();

        $provinceModel->delete();

        $response = $this->getJson("/api/v1/provinces/{$provinceModel->id}");

        $response->assertGone()
            ->assertExactJson([
                'type' => 'about:blank',
                'title' => 'Gone',
                'status' => 410,
                'detail' => "Province {$provinceModel->id} has been retired.",
                'instance' => (string) '/api/v1/provinces/'.$provinceModel->id,
            ]);
    }

    public function test_problem_response_has_correct_content_type(): void
    {
        $this->seed(ProvinceSeeder::class);
        $response = $this->getJson('/api/v1/provinces/999');

        $response->assertHeader('Content-Type', 'application/problem+json');
    }

    public function test_invalid_method_returns_problem_details(): void
    {
        $this->seed(ProvinceSeeder::class);
        $response = $this->postJson('/api/v1/provinces/1');

        $response->assertStatus(405)
            ->assertExactJson([
                'type' => 'about:blank',
                'title' => 'Method Not Allowed',
                'status' => 405,
                'detail' => 'The POST method is not supported for route api/v1/provinces/1. Supported methods: GET, HEAD.',
                'instance' => '/api/v1/provinces/1',
            ])
            ->assertHeader('Allow', 'GET, HEAD');
    }

    public function test_for_server_response_has_correct_content_type(): void
    {
        $this->seed(ProvinceSeeder::class);

        $this->app->instance(ProvinceController::class, new class extends ProvinceController
        {
            public function show(Province $province): ProvinceResource
            {
                throw new \RuntimeException('Simulated server error');
            }
        });
        $response = $this->getJson('/api/v1/provinces/1');

        $response->assertStatus(500)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertExactJson([
                'type' => 'about:blank',
                'title' => 'Internal Server Error',
                'status' => 500,
                'detail' => 'An unexpected error occurred.',
                'instance' => '/api/v1/provinces/1',
            ]);
    }
}
