<?php

namespace Tests\OkfEval;

use App\Models\User;
use Database\Seeders\GeoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * OKF journey — M3 acceptance tests (grader). Written by the coach, not part of the app suite.
 * Drives the API end to end over HTTP only: log in, create a key, use it, revoke it, log out.
 */
class M3AcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private const NEAREST = '/api/v1/cities/nearest?lat=6.93&lng=79.85&limit=3';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(GeoDataSeeder::class);
    }

    public function test_a_partner_can_log_in_create_a_key_use_it_and_revoke_it(): void
    {
        $partner = User::factory()->create();
        $sessionToken = $this->logIn($partner);

        $created = $this->withToken($sessionToken)
            ->postJson('/api/v1/api-keys', ['name' => 'Courier prod', 'environment' => 'live'])
            ->assertCreated();
        $plainKey = $created->json('data.key');
        $keyId = $created->json('data.id');

        $this->assertMatchesRegularExpression('/\Ageo_live_[A-Za-z0-9]+\z/', $plainKey);
        $this->assertStringContainsString('no-store', (string) $created->headers->get('Cache-Control'));

        $this->freshClient()->withToken($plainKey)->getJson(self::NEAREST)->assertOk();

        $this->freshClient()->withToken($sessionToken)
            ->postJson("/api/v1/api-keys/{$keyId}/revoke")
            ->assertOk();

        $revoked = $this->freshClient()->withToken($plainKey)->getJson(self::NEAREST)->assertUnauthorized();
        $this->assertProblem($revoked);
        $this->assertStringContainsStringIgnoringCase('revoked', (string) $revoked->json('detail'));
        $this->assertStringStartsWith('Bearer', (string) $revoked->headers->get('WWW-Authenticate'));
    }

    public function test_the_plain_key_is_never_stored_or_listed(): void
    {
        $partner = User::factory()->create();
        $sessionToken = $this->logIn($partner);

        $plainKey = $this->withToken($sessionToken)
            ->postJson('/api/v1/api-keys', ['name' => 'Courier prod', 'environment' => 'live'])
            ->assertCreated()
            ->json('data.key');

        $row = (array) DB::table('api_keys')->sole();
        foreach ($row as $column => $value) {
            $this->assertNotSame($plainKey, $value, "Column '{$column}' stores the plain key.");
        }
        $this->assertContains(hash('sha256', $plainKey), $row, 'No column holds the SHA-256 hash of the key.');

        $listing = $this->freshClient()->withToken($sessionToken)->getJson('/api/v1/api-keys')->assertOk();
        $this->assertStringNotContainsString($plainKey, $listing->getContent());
        $this->assertStringNotContainsString(hash('sha256', $plainKey), $listing->getContent());
    }

    public function test_a_valid_key_sent_in_the_url_is_still_rejected(): void
    {
        $plainKey = $this->createKeyThroughTheApi(User::factory()->create());

        $response = $this->freshClient()->getJson(self::NEAREST.'&api_key='.$plainKey)->assertBadRequest();
        $this->assertProblem($response);

        $alsoWithHeader = $this->freshClient()->withToken($plainKey)->getJson(self::NEAREST.'&api_key='.$plainKey);
        $alsoWithHeader->assertBadRequest();
    }

    public function test_logout_invalidates_the_session_token_but_not_the_partners_api_keys(): void
    {
        $partner = User::factory()->create();
        $plainKey = $this->createKeyThroughTheApi($partner);
        $sessionToken = $this->logIn($partner);

        $this->freshClient()->withToken($sessionToken)->deleteJson('/api/v1/auth/tokens/current')->assertNoContent();

        $this->assertProblem(
            $this->freshClient()->withToken($sessionToken)->getJson('/api/v1/api-keys')->assertUnauthorized()
        );
        $this->freshClient()->withToken($plainKey)->getJson(self::NEAREST)->assertOk();
    }

    public function test_one_partner_cannot_see_or_touch_another_partners_keys(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $ownerToken = $this->logIn($owner);
        $created = $this->withToken($ownerToken)
            ->postJson('/api/v1/api-keys', ['name' => 'Owner key', 'environment' => 'live'])
            ->assertCreated();
        $plainKey = $created->json('data.key');
        $keyId = $created->json('data.id');

        $intruderToken = $this->logIn($intruder);
        $this->assertSame([], $this->freshClient()->withToken($intruderToken)->getJson('/api/v1/api-keys')->assertOk()->json('data'));
        $this->freshClient()->withToken($intruderToken)->postJson("/api/v1/api-keys/{$keyId}/revoke")->assertNotFound();
        $this->freshClient()->withToken($intruderToken)->postJson("/api/v1/api-keys/{$keyId}/roll")->assertNotFound();

        $this->freshClient()->withToken($plainKey)->getJson(self::NEAREST)->assertOk();
        $this->assertSame(1, DB::table('api_keys')->count(), 'The intruder managed to create a key by rolling.');
    }

    public function test_expired_keys_are_rejected_and_cannot_be_revived_by_rolling(): void
    {
        $partner = User::factory()->create();
        $sessionToken = $this->logIn($partner);
        $created = $this->withToken($sessionToken)
            ->postJson('/api/v1/api-keys', ['name' => 'Short lived', 'environment' => 'live'])
            ->assertCreated();

        DB::table('api_keys')->where('id', $created->json('data.id'))->update(['expires_at' => now()->subMinute()]);

        $this->assertProblem($this->freshClient()->withToken($created->json('data.key'))->getJson(self::NEAREST)->assertUnauthorized());
        $this->freshClient()->withToken($sessionToken)->postJson("/api/v1/api-keys/{$created->json('data.id')}/roll")->assertStatus(409);
        $this->freshClient()->withToken($created->json('data.key'))->getJson(self::NEAREST)->assertUnauthorized();
    }

    public function test_a_key_without_the_nearest_ability_gets_403_insufficient_scope(): void
    {
        $partner = User::factory()->create();
        $plainKey = $this->withToken($this->logIn($partner))
            ->postJson('/api/v1/api-keys', ['name' => 'Writer', 'environment' => 'live', 'abilities' => ['suggestions:write']])
            ->assertCreated()
            ->json('data.key');

        $response = $this->freshClient()->withToken($plainKey)->getJson(self::NEAREST)->assertForbidden();
        $this->assertProblem($response);
        $this->assertStringContainsString('insufficient_scope', (string) $response->headers->get('WWW-Authenticate'));
    }

    public function test_partners_cannot_grant_themselves_unknown_or_wildcard_abilities(): void
    {
        $sessionToken = $this->logIn(User::factory()->create());

        foreach ([['*'], ['admin:all']] as $abilities) {
            $this->freshClient()->withToken($sessionToken)
                ->postJson('/api/v1/api-keys', ['name' => 'Greedy', 'environment' => 'live', 'abilities' => $abilities])
                ->assertUnprocessable();
        }

        $this->assertSame(0, DB::table('api_keys')->count());
    }

    public function test_login_does_not_reveal_which_emails_exist_and_is_throttled(): void
    {
        User::factory()->create(['email' => 'partner@example.com']);

        $unknown = $this->postJson('/api/v1/auth/tokens', ['email' => 'nobody@example.com', 'password' => 'wrong', 'device_name' => 'cli']);
        $wrong = $this->postJson('/api/v1/auth/tokens', ['email' => 'partner@example.com', 'password' => 'wrong', 'device_name' => 'cli']);

        $this->assertSame($unknown->getStatusCode(), $wrong->getStatusCode());
        $this->assertSame($unknown->getContent(), $wrong->getContent());

        $last = null;
        foreach (range(1, 6) as $attempt) {
            $last = $this->postJson('/api/v1/auth/tokens', ['email' => 'partner@example.com', 'password' => 'wrong', 'device_name' => 'cli']);
        }
        $last->assertStatus(429);
        $this->assertNotNull($last->headers->get('Retry-After'));
    }

    public function test_changing_the_password_logs_out_other_devices_but_keeps_api_keys_working(): void
    {
        $partner = User::factory()->create();
        $plainKey = $this->createKeyThroughTheApi($partner);
        $laptop = $this->logIn($partner, 'laptop');
        $phone = $this->logIn($partner, 'phone');

        $this->freshClient()->withToken($laptop)->putJson('/api/v1/auth/password', [
            'current_password' => 'password',
            'password' => 'a much longer new password',
            'password_confirmation' => 'a much longer new password',
        ])->assertNoContent();

        $this->freshClient()->withToken($phone)->getJson('/api/v1/api-keys')->assertUnauthorized();
        $this->freshClient()->withToken($laptop)->getJson('/api/v1/api-keys')->assertOk();
        $this->freshClient()->withToken($plainKey)->getJson(self::NEAREST)->assertOk();
    }

    public function test_public_read_endpoints_stay_open_without_any_credentials(): void
    {
        foreach (['/api/v1/provinces', '/api/v1/districts/5', '/api/v1/cities?limit=5', '/api/v1/cities/1837', '/api/v1/postal-codes/00100/cities'] as $uri) {
            $this->freshClient()->getJson($uri)->assertOk();
        }
        $this->freshClient()->getJson(self::NEAREST)->assertUnauthorized();
    }

    public function test_the_spec_declares_security_on_every_operation(): void
    {
        $spec = Yaml::parseFile(base_path('docs/openapi.yaml'));
        $schemes = array_keys($spec['components']['securitySchemes'] ?? []);
        $this->assertNotEmpty($schemes, 'No securitySchemes in the spec.');

        foreach ($spec['paths'] as $path => $operations) {
            foreach ($operations as $method => $operation) {
                if (! in_array($method, ['get', 'post', 'put', 'patch', 'delete'], true)) {
                    continue;
                }
                $this->assertArrayHasKey('security', $operation, strtoupper($method)." {$path} does not declare security (use [] for public).");
            }
        }

        $nearestSchemes = array_merge(...array_map('array_keys', $spec['paths']['/v1/cities/nearest']['get']['security']));
        $this->assertNotEmpty($nearestSchemes, 'nearest is documented as public.');

        $listKeysSchemes = array_merge(...array_map('array_keys', $spec['paths']['/v1/api-keys']['get']['security']));
        $this->assertNotEmpty($listKeysSchemes, 'GET /v1/api-keys is documented as public.');
        $this->assertNotSame($nearestSchemes, $listKeysSchemes, 'API keys and user logins should be documented as different schemes.');
    }

    private function logIn(User $user, string $device = 'grader'): string
    {
        $response = $this->freshClient()->postJson('/api/v1/auth/tokens', [
            'email' => $user->email,
            'password' => 'password',
            'device_name' => $device,
        ])->assertCreated();

        $token = $response->json('data.token') ?? $response->json('token');
        $this->assertIsString($token, 'Login response has no token.');

        return $token;
    }

    private function createKeyThroughTheApi(User $user): string
    {
        return $this->freshClient()->withToken($this->logIn($user, 'key-setup'))
            ->postJson('/api/v1/api-keys', ['name' => 'Courier prod', 'environment' => 'live'])
            ->assertCreated()
            ->json('data.key');
    }

    /**
     * Each call behaves like a new HTTP client: no leftover headers and no user cached in the guards.
     */
    private function freshClient(): static
    {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];

        return $this;
    }

    private function assertProblem(TestResponse $response): void
    {
        $this->assertStringStartsWith('application/problem+json', (string) $response->headers->get('Content-Type'));
        foreach (['trace', 'exception', 'file', 'line'] as $leakedKey) {
            $this->assertArrayNotHasKey($leakedKey, $response->json());
        }
    }
}
