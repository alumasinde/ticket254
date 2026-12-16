<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Short "how long ago" text for staff lists ("4 min ago", "3 h ago").
 * Agents scan a queue for what has gone quiet; a relative age reads faster
 * than a timestamp they must compare with the clock.
 */
final class Ago
{
    public static function format(?string $utc, ?int $now = null): string
    {
        if ($utc === null || $utc === '') {
            return '';
        }

        $time = strtotime(str_ends_with($utc, 'Z') ? $utc : $utc . ' UTC');

        if ($time === false) {
            return '';
        }

        $seconds = max(0, ($now ?? time()) - $time);

        return match (true) {
            $seconds < 60 => 'just now',
            $seconds < 3600 => intdiv($seconds, 60) . ' min ago',
            $seconds < 86400 => intdiv($seconds, 3600) . ' h ago',
            $seconds < 86400 * 30 => intdiv($seconds, 86400) . ' d ago',
            default => gmdate('j M Y', $time),
        };
    }
}
