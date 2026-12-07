<?php

use App\Models\ApiKey;
use App\Models\City;
use App\Services\ApiKeyGenerator;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\ProvinceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Api\AssertsOpenApiContract;

uses(RefreshDatabase::class, AssertsOpenApiContract::class);

test('requires a bearer api key for nearest cities', function (): void {
    $response = $this->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
        ->assertUnauthorized()
        ->assertJsonPath('detail', 'Missing API key. Send it as Authorization: Bearer <key>.')
        ->assertHeader('WWW-Authenticate', 'Bearer realm="geo-api"')
        ->assertHeader('Content-Type', 'application/problem+json');

    $this->assertMatchesOpenApi($response);
});

test('rejects a missing key before validating nearest city inputs', function (): void {
    $this->getJson('/api/v1/cities/nearest?lat=91&lng=79.8')
        ->assertUnauthorized()
        ->assertJsonPath('detail', 'Missing API key. Send it as Authorization: Bearer <key>.')
        ->assertHeader('WWW-Authenticate', 'Bearer realm="geo-api"');
});

test('allows nearest cities with a valid api key', function (): void {
    $this->withApiKey()
        ->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
        ->assertOk()
        ->assertExactJson(['data' => []]);
});

test('rejects a revoked key for nearest cities', function (): void {
    $plainToken = 'geo_test_'.Str::random(ApiKeyGenerator::SECRET_LENGTH);
    ApiKey::factory()->revoked()->create([
        'hash' => hash('sha256', $plainToken),
        'environment' => 'test',
    ]);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
        ->assertUnauthorized()
        ->assertJsonPath('detail', 'This API key has been revoked. Ask an administrator for a replacement.')
        ->assertHeader('Content-Type', 'application/problem+json');
});

test('rejects an api key in the nearest cities query string', function (): void {
    $plainToken = 'geo_test_'.Str::random(ApiKeyGenerator::SECRET_LENGTH);

    $this->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8&api_key='.$plainToken)
        ->assertBadRequest()
        ->assertJsonPath('detail', 'Send your key in the Authorization header.')
        ->assertHeader('Content-Type', 'application/problem+json');
});

dataset('public read endpoints', [
    'province index' => ['/api/v1/provinces'],
    'province show' => ['/api/v1/provinces/1'],
    'city index' => ['/api/v1/cities'],
    'city show' => ['/api/v1/cities/1'],
    'district index' => ['/api/v1/districts'],
    'district show' => ['/api/v1/districts/1'],
    'postal code cities' => ['/api/v1/postal-codes/00100/cities'],
    'districts by province' => ['/api/v1/provinces/1/districts'],
]);

test('public read endpoints remain accessible without an api key', function (string $url): void {
    $this->seed(ProvinceSeeder::class);
    $this->seed(DistrictSeeder::class);

    $city = new City;
    $city->district_id = 1;
    $city->name_en = 'Colombo';
    $city->postcode = '00100';
    $city->latitude = 6.9;
    $city->longitude = 79.8;
    $city->save();

    $this->getJson($url)->assertOk();
})->with('public read endpoints');
