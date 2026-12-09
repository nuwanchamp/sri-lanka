<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('api key rate limit returns 429 with Retry-After after the configured limit', function (): void {
    config(['geo.rate_limits.api_key_per_minute' => 2]);

    $this->withApiKey();
    $url = '/api/v1/cities/nearest?lat=6.9&lng=79.8';

    $this->getJson($url)->assertOk();
    $this->getJson($url)->assertOk();
    $this->getJson($url)
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertHeader('Content-Type', 'application/problem+json');
});

test('a different api key can request nearest cities while the first key is blocked', function (): void {
    config(['geo.rate_limits.api_key_per_minute' => 2]);

    $url = '/api/v1/cities/nearest?lat=6.9&lng=79.8';
    $this->withApiKey();

    $this->getJson($url)->assertOk();
    $this->getJson($url)->assertOk();
    $this->getJson($url)->assertTooManyRequests();

    $this->withApiKey()
        ->getJson($url)
        ->assertOk();
});

test('nearest cities responses include the remaining api key requests', function (): void {
    config(['geo.rate_limits.api_key_per_minute' => 3]);

    $this->withApiKey()
        ->getJson('/api/v1/cities/nearest?lat=6.9&lng=79.8')
        ->assertOk()
        ->assertHeader('X-RateLimit-Remaining', '2');
});

test('public read requests from one ip are rate limited', function (): void {
    config(['geo.rate_limits.public_per_minute' => 2]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10']);

    $this->getJson('/api/v1/provinces')->assertOk();
    $this->getJson('/api/v1/provinces')->assertOk();
    $this->getJson('/api/v1/provinces')
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertHeader('Content-Type', 'application/problem+json');
});
