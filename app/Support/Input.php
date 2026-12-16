<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Reads request values that are expected to be text.
 *
 * PHP builds arrays from field names like email[]=x, and a plain (string)
 * cast on an array raises a warning that the error handler turns into a 500.
 * Anything that is not a scalar reads as empty, so the normal "required"
 * or "invalid" checks answer with a 4xx instead.
 */
final class Input
{
    public static function text(mixed $value, string $default = ''): string
    {
        if ($value === null) {
            return $default;
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value) || is_bool($value)) {
            return (string) $value;
        }

        return '';
    }
}
