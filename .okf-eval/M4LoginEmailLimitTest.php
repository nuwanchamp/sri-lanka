<?php

namespace Tests\OkfEval;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * OKF journey — M4 kata 2 "per-email hourly login limit" grader. Written by the coach, not part of the app suite.
 * HTTP-level checks: failed logins are counted per email across all IPs, a full bucket refuses even a correct
 * password from an unknown source, a source that logged in before is exempt, success clears the count,
 * and unknown emails are treated exactly like known ones.
 */
class M4LoginEmailLimitTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'alice@example.com';

    protected function setUp(): void
    {
        parent::setUp();

        config(['geo.rate_limits.login_failures_per_email_per_hour' => 3]);
        User::factory()->create(['email' => self::EMAIL]);
    }

    public function test_failures_from_many_ips_fill_one_per_email_bucket(): void
    {
        $this->login(self::EMAIL, 'wrong', '198.51.100.1')->assertUnprocessable();
        $this->login('ALICE@example.com', 'wrong', '198.51.100.2')->assertUnprocessable();
        $this->login(self::EMAIL, 'wrong', '198.51.100.3')->assertUnprocessable();

        $blocked = $this->login(self::EMAIL, 'wrong', '198.51.100.4')
            ->assertTooManyRequests()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('status', 429);

        $this->assertGreaterThan(
            60,
            (int) $blocked->headers->get('Retry-After'),
            'The per-email bucket is hourly, so Retry-After should be longer than a minute.',
        );
    }

    public function test_a_full_bucket_refuses_even_the_correct_password_from_an_unknown_source(): void
    {
        $this->fillBucketFor(self::EMAIL);

        $this->login(self::EMAIL, 'password', '203.0.113.50')->assertTooManyRequests();
    }

    public function test_a_source_that_logged_in_before_is_exempt_and_its_success_clears_the_count(): void
    {
        $this->login(self::EMAIL, 'password', '203.0.113.10')->assertCreated();

        $this->fillBucketFor(self::EMAIL);

        $this->login(self::EMAIL, 'password', '203.0.113.10')->assertCreated();

        $this->login(self::EMAIL, 'password', '203.0.113.11')->assertCreated();
    }

    public function test_a_trusted_source_gets_a_normal_answer_for_a_wrong_password_while_the_bucket_is_full(): void
    {
        $this->login(self::EMAIL, 'password', '203.0.113.20')->assertCreated();

        $this->fillBucketFor(self::EMAIL);

        $this->login(self::EMAIL, 'wrong', '203.0.113.20')->assertUnprocessable();
    }

    public function test_successful_logins_do_not_use_up_the_bucket(): void
    {
        foreach (range(1, 5) as $login) {
            $this->login(self::EMAIL, 'password', "203.0.113.3{$login}")->assertCreated();
        }

        $this->login(self::EMAIL, 'wrong', '198.51.100.40')->assertUnprocessable();
    }

    public function test_unknown_emails_are_limited_exactly_like_known_ones(): void
    {
        $this->fillBucketFor(self::EMAIL);
        $this->fillBucketFor('nobody@example.com');

        $known = $this->login(self::EMAIL, 'wrong', '198.51.100.60')->assertTooManyRequests();
        $unknown = $this->login('nobody@example.com', 'wrong', '198.51.100.61')->assertTooManyRequests();

        $this->assertSame($known->json('detail'), $unknown->json('detail'));
        $this->assertSame($known->json('type'), $unknown->json('type'));
    }

    public function test_one_full_bucket_does_not_affect_other_emails(): void
    {
        User::factory()->create(['email' => 'bob@example.com']);
        $this->fillBucketFor(self::EMAIL);

        $this->login('bob@example.com', 'password', '198.51.100.70')->assertCreated();
    }

    public function test_the_bucket_empties_after_an_hour(): void
    {
        $this->fillBucketFor(self::EMAIL);
        $this->login(self::EMAIL, 'password', '203.0.113.80')->assertTooManyRequests();

        $this->travel(61)->minutes();

        $this->login(self::EMAIL, 'password', '203.0.113.80')->assertCreated();
    }

    /**
     * Three failures from three different IPs: no email+IP or per-IP bucket comes close to full.
     */
    private function fillBucketFor(string $email): void
    {
        foreach (['198.51.100.21', '198.51.100.22', '198.51.100.23'] as $ip) {
            $this->login($email, 'wrong', $ip)->assertUnprocessable();
        }
    }

    private function login(string $email, string $password, string $ip): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/auth/tokens', [
                'email' => $email,
                'password' => $password,
                'device_name' => 'grader',
            ]);
    }
}
