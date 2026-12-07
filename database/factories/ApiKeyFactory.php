<?php

namespace Database\Factories;

use App\Models\ApiKey;
use App\Models\User;
use App\Services\ApiKeyGenerator;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ApiKey>
 */
class ApiKeyFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $environment = fake()->randomElement(['live', 'test']);
        $plain = 'geo_'.$environment.'_'.Str::random(ApiKeyGenerator::SECRET_LENGTH);

        return [
            'hash' => hash('sha256', $plain),
            'expires_at' => now()->addDays(30),
            'revoked_at' => null,
            'last_used_at' => null,
            'abilities' => config('geo.api_key_abilities.default'),
            'user_id' => User::factory(),
            'environment' => $environment,
            'name' => $this->faker->words(2, true),
            'last_four' => Str::substr($plain, -4),
        ];
    }

    public function revoked(): static
    {
        return $this->state(fn (array $attributes): array => [
            'revoked_at' => now(),
        ]);
    }

    public function expired(): static
    {
        return $this->state(fn (array $attributes): array => [
            'expires_at' => now()->subDay(),
        ]);
    }
}
