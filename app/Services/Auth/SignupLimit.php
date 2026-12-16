<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Core\Exceptions\HttpException;
use App\Support\RateLimiter;

/**
 * Caps how many workspaces one IP address can create through public sign-up
 * (security.signup.max_per_ip per security.signup.window_hours). Only sign-ups
 * that succeed count, so a typo in the form never uses up the allowance.
 */
final class SignupLimit
{
    public function __construct(private readonly RateLimiter $limiter)
    {
    }

    public const MESSAGE = 'Too many new workspaces from your network today. '
        . 'Try again later, or ask the person who set one up to invite you.';

    /**
     * Seconds until this IP can sign up again, or null when it can now.
     */
    public function retryAfter(string $ip): ?int
    {
        $max = $this->max();

        return $max === 0 ? null : $this->limiter->retryAfter($this->key($ip), $max);
    }

    public function ensureAllowed(string $ip): void
    {
        $retry = $this->retryAfter($ip);

        if ($retry !== null) {
            throw new HttpException(429, self::MESSAGE, ['Retry-After' => (string) $retry], 'rate_limited');
        }
    }

    public function record(string $ip): void
    {
        $max = $this->max();

        if ($max === 0) {
            return;
        }

        $this->limiter->attempt([$this->key($ip)], $max, $this->windowSeconds());
    }

    private function key(string $ip): string
    {
        return 'register:ip:' . $ip;
    }

    private function max(): int
    {
        return max(0, (int) config('security.signup.max_per_ip', 3));
    }

    private function windowSeconds(): int
    {
        return max(1, (int) config('security.signup.window_hours', 24)) * 3600;
    }
}
