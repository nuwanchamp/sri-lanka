<?php

namespace Tests;

use App\Models\ApiKey;
use App\Services\ApiKeyGenerator;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    protected function withApiKey(): static
    {
        $plainToken = 'geo_test_'.Str::random(ApiKeyGenerator::SECRET_LENGTH);

        ApiKey::factory()->create([
            'hash' => hash('sha256', $plainToken),
            'environment' => 'test',
        ]);

        $this->withHeader('Authorization', 'Bearer '.$plainToken);

        return $this;
    }
}
