<?php

use App\Models\ApiKey;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('casts date fields and hides the hash when serialized', function () {
    $apiKey = ApiKey::factory()
        ->revoked()
        ->create(['last_used_at' => now()]);

    expect($apiKey->expires_at)->toBeInstanceOf(CarbonInterface::class);
    expect($apiKey->last_used_at)->toBeInstanceOf(CarbonInterface::class);
    expect($apiKey->revoked_at)->toBeInstanceOf(CarbonInterface::class);
    $this->assertArrayNotHasKey('hash', $apiKey->toArray());
});

test('belongs to its owner', function () {
    $user = User::factory()->create();
    $apiKey = ApiKey::factory()->for($user)->create();

    $this->assertTrue($apiKey->user->is($user));
});

test('deletes its keys when the owner is deleted', function () {
    $user = User::factory()->create();
    $apiKey = ApiKey::factory()->for($user)->create();

    $user->delete();

    $this->assertDatabaseMissing('api_keys', ['id' => $apiKey->id]);
});

test('is usable while unrevoked and unexpired', function () {
    $apiKey = ApiKey::factory()->create();

    $this->assertTrue($apiKey->isUsable());
});

test('is not usable after revocation', function () {
    $apiKey = ApiKey::factory()->revoked()->create();

    $this->assertFalse($apiKey->isUsable());
});

test('is not usable after expiration', function () {
    $apiKey = ApiKey::factory()->expired()->create();

    $this->assertFalse($apiKey->isUsable());
});
