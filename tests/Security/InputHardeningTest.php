<?php

declare(strict_types=1);

namespace Tests\Security;

use App\Support\Input;
use App\Support\RateLimiter;
use Tests\Support\BuildsWorkspaces;
use Tests\TestCase;

final class InputHardeningTest extends TestCase
{
    use BuildsWorkspaces;

    public function test_text_input_ignores_arrays_and_keeps_scalars(): void
    {
        $this->assertSame('', Input::text(['a']));
        $this->assertSame('fallback', Input::text(null, 'fallback'));
        $this->assertSame('42', Input::text(42));
        $this->assertSame('hello', Input::text('hello'));
    }

    public function test_an_absurdly_long_login_email_is_rejected_without_a_crash(): void
    {
        $email = str_repeat('a', 300) . '@example.com';

        $response = $this->post('/api/v1/auth/login', [
            'email' => $email,
            'password' => 'secret-password',
        ], ['Accept' => 'application/json', 'Content-Type' => 'application/json']);

        $this->assertLessThan(500, $response->status(), $response->content());
        $this->assertGreaterThanOrEqual(400, $response->status());
    }

    public function test_long_rate_limit_keys_fit_the_column_and_stay_distinct(): void
    {
        $a = RateLimiter::storageKey('login:email:' . str_repeat('é', 200) . 'a');
        $b = RateLimiter::storageKey('login:email:' . str_repeat('é', 200) . 'b');

        $this->assertLessThanOrEqual(190, mb_strlen($a));
        $this->assertNotSame($a, $b);
        $this->assertTrue(mb_check_encoding($a, 'UTF-8'));
        $this->assertSame('login:ip:1.2.3.4', RateLimiter::storageKey('login:ip:1.2.3.4'));
    }
}
