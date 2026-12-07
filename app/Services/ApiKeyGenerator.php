<?php

namespace App\Services;

use Illuminate\Support\Str;
use InvalidArgumentException;

class ApiKeyGenerator
{
    public const SECRET_LENGTH = 32;

    /**
     * @return array{plain: string, key_hash: string, last_four: string}
     */
    public function generateApiKey(string $environment): array
    {
        $this->validateEnvironment($environment);

        $plain = 'geo_'.$environment.'_'.Str::random(self::SECRET_LENGTH);

        return [
            'plain' => $plain,
            'key_hash' => hash('sha256', $plain),
            'last_four' => substr($plain, -4),
        ];
    }

    private function validateEnvironment(string $environment): void
    {
        $validEnvironments = ['live', 'test'];
        if (! in_array($environment, $validEnvironments, true)) {
            throw new InvalidArgumentException("Invalid environment: $environment");
        }
    }
}
