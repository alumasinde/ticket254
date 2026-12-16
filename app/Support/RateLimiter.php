<?php

declare(strict_types=1);

namespace App\Support;

use App\Database\Database;

final class RateLimiter
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Records one hit against every key and returns the seconds to wait when any
     * key is over its limit, or null when the attempt is allowed.
     *
     * @param list<string> $keys
     */
    public function attempt(array $keys, int $maxAttempts, int $decaySeconds): ?int
    {
        $retryAfter = null;

        foreach ($keys as $key) {
            $retry = $this->hit($key, $maxAttempts, $decaySeconds);

            if ($retry !== null) {
                $retryAfter = max($retryAfter ?? 0, $retry);
            }
        }

        return $retryAfter;
    }

    /**
     * Read-only check: the seconds to wait when $key already has $maxAttempts
     * hits in its current window, or null when one more is allowed. Records
     * nothing, so a caller can count only the attempts that succeed.
     */
    public function retryAfter(string $key, int $maxAttempts): ?int
    {
        $row = $this->db->selectOne(
            'SELECT hits, expires_at FROM rate_limits WHERE limiter_key = ? AND expires_at > UTC_TIMESTAMP()',
            [self::storageKey($key)],
        );

        if ($row === null || (int) $row['hits'] < $maxAttempts) {
            return null;
        }

        $expiresAt = strtotime((string) $row['expires_at'] . ' UTC');

        return $expiresAt === false ? 60 : max(1, $expiresAt - time());
    }

    /**
     * Deletes windows that expired more than $graceDays ago.
     */
    public function prune(int $graceDays = 1): int
    {
        $days = max(0, $graceDays);

        return $this->db->statement(
            'DELETE FROM rate_limits WHERE expires_at < UTC_TIMESTAMP() - INTERVAL ' . $days . ' DAY',
        )->rowCount();
    }

    /**
     * rate_limits.limiter_key is VARCHAR(190). Keys built from user input,
     * like a very long login email, are shortened to a readable prefix plus a
     * hash so the insert cannot fail and two long keys never share a bucket.
     */
    public static function storageKey(string $key): string
    {
        if (strlen($key) <= 190) {
            return $key;
        }

        return mb_strcut($key, 0, 120, 'UTF-8') . '#' . hash('sha256', $key);
    }

    private function hit(string $key, int $maxAttempts, int $decaySeconds): ?int
    {
        $key = self::storageKey($key);
        $now = time();
        $nowSql = gmdate('Y-m-d H:i:s', $now);
        $expiresSql = gmdate('Y-m-d H:i:s', $now + max(1, $decaySeconds));

        $this->db->statement(
            'INSERT INTO rate_limits (limiter_key, hits, window_started_at, expires_at) '
            . 'VALUES (?, 1, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE '
            . 'hits = IF(expires_at <= ?, 1, hits + 1), '
            . 'window_started_at = IF(expires_at <= ?, ?, window_started_at), '
            . 'expires_at = IF(expires_at <= ?, ?, expires_at)',
            [$key, $nowSql, $expiresSql, $nowSql, $nowSql, $nowSql, $nowSql, $expiresSql],
        );

        $row = $this->db->selectOne(
            'SELECT hits, expires_at FROM rate_limits WHERE limiter_key = ?',
            [$key],
        );

        if ($row === null) {
            return null;
        }

        if ((int) $row['hits'] <= $maxAttempts) {
            return null;
        }

        $expiresAt = strtotime((string) $row['expires_at'] . ' UTC');

        return $expiresAt === false ? max(1, $decaySeconds) : max(1, $expiresAt - $now);
    }
}
