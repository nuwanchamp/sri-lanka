<?php

use App\Services\ApiKeyGenerator;

test('generates a key for the selected partner environment', function (string $environment) {
    $result = (new ApiKeyGenerator)->generateApiKey($environment);

    expect(array_keys($result))->toBe(['plain', 'key_hash', 'last_four']);
    expect($result['plain'])->toMatch(sprintf(
        '/\Ageo_'.$environment.'_[A-Za-z0-9]{%d}\z/',
        ApiKeyGenerator::SECRET_LENGTH,
    ));
    expect($result['key_hash'])->toBe(hash('sha256', $result['plain']));
    expect($result['last_four'])->toBe(substr($result['plain'], -4));
})->with(['live', 'test']);

test('rejects an unsupported partner environment', function () {
    expect(fn () => (new ApiKeyGenerator)->generateApiKey('invalid'))
        ->toThrow(InvalidArgumentException::class, 'Invalid environment: invalid');
});
