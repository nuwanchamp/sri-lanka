<?php

namespace Tests;

use App\Models\ApiKey;
use App\Services\ApiKeyGenerator;
use Closure;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    /**
     * @param  (Closure(Factory<ApiKey>): Factory<ApiKey>)|null  $factoryState
     */
    protected function withApiKey(?Closure $factoryState = null): static
    {
        $plainToken = 'geo_test_'.Str::random(ApiKeyGenerator::SECRET_LENGTH);
        $factory = ApiKey::factory();

        if ($factoryState !== null) {
            $factory = $factoryState($factory);
        }

        $factory->create([
            'hash' => hash('sha256', $plainToken),
            'environment' => 'test',
        ]);

        $this->withHeader('Authorization', 'Bearer '.$plainToken);

        return $this;
    }
}
