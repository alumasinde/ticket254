<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Services\Auth\SignupLimit;
use Tests\Support\BuildsWorkspaces;
use Tests\TestCase;

final class SignupLimitTest extends TestCase
{
    use BuildsWorkspaces;

    public function test_the_default_is_three_workspaces_per_ip_per_day(): void
    {
        $config = require BASE_PATH . '/config/security.php';
        $saved = $_ENV;

        try {
            unset($_ENV['REGISTER_MAX_PER_IP'], $_ENV['REGISTER_WINDOW_HOURS']);
            putenv('REGISTER_MAX_PER_IP');
            $config = require BASE_PATH . '/config/security.php';
        } finally {
            $_ENV = $saved;
            putenv('REGISTER_MAX_PER_IP=0');
        }

        $this->assertSame(3, $config['signup']['max_per_ip']);
        $this->assertSame(24, $config['signup']['window_hours']);
    }

    public function test_api_sign_up_stops_after_the_cap_with_a_429(): void
    {
        $this->setCap(2);

        $this->registerViaApi();
        $this->registerViaApi();

        $payload = $this->registrationPayload();
        $response = $this->post('/api/v1/auth/register', $payload, ['Accept' => 'application/json']);

        $this->assertSame(429, $response->status(), $response->content());
        $body = $this->jsonBody($response);
        $this->assertSame('rate_limited', $body['error']['code']);
        $this->assertSame(SignupLimit::MESSAGE, $body['error']['message']);
        $retry = (int) $response->header('Retry-After');
        $this->assertGreaterThan(0, $retry);
        $this->assertLessThanOrEqual(24 * 3600, $retry);
        $this->assertSame(0, $this->db()->table('users')->where('email', $payload['email'])->count());

        $row = $this->db()->table('rate_limits')->where('limiter_key', 'register:ip:127.0.0.1')->first();
        $this->assertNotNull($row);
        $this->assertSame(2, (int) $row['hits']);
    }

    public function test_failed_sign_ups_do_not_use_up_the_allowance(): void
    {
        $this->setCap(1);

        $bad = $this->post('/api/v1/auth/register', $this->registrationPayload(['password' => 'short']), [
            'Accept' => 'application/json',
        ]);
        $this->assertSame(422, $bad->status());

        $first = $this->registerViaApi();
        $duplicate = $this->post('/api/v1/auth/register', $this->registrationPayload([
            'email' => $first['payload']['email'],
        ]), ['Accept' => 'application/json']);
        $this->assertSame(429, $duplicate->status(), 'The one allowed sign-up was used.');
    }

    public function test_the_web_form_shows_the_limit_as_a_form_error(): void
    {
        $this->setCap(1);
        $this->registerViaApi();
        $this->session->destroy();

        $this->get('/register');
        $token = (string) $this->session->get('_token');
        $payload = $this->registrationPayload();

        $response = $this->post('/register', $payload + ['_token' => $token], [
            'Referer' => 'http://localhost/register',
        ]);

        $this->assertSame(302, $response->status());
        $this->assertSame('/register', $response->header('Location'));
        $this->assertSame(SignupLimit::MESSAGE, $this->session->get('errors')['workspace_name']);
        $this->assertSame(0, $this->db()->table('users')->where('email', $payload['email'])->count());

        $page = $this->get('/register');
        $this->assertStringContainsString('Too many new workspaces from your network today.', $page->content());
    }

    public function test_zero_turns_the_cap_off(): void
    {
        $this->setCap(0);

        for ($i = 0; $i < 4; $i++) {
            $this->registerViaApi();
        }

        $this->assertNull($this->db()->table('rate_limits')->where('limiter_key', 'register:ip:127.0.0.1')->first());
    }

    private function setCap(int $max): void
    {
        $this->app->container()->get('config')->set('security.signup.max_per_ip', $max);
    }
}
