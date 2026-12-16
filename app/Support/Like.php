<?php

declare(strict_types=1);

namespace App\Support;

final class Like
{
    /**
     * A LIKE pattern that matches $term anywhere, with % and _ in the term
     * treated as plain characters (MariaDB's default escape is backslash).
     * Without this, searching "_" or "%" matched every row.
     */
    public static function contains(string $term): string
    {
        return '%' . addcslashes($term, '\\%_') . '%';
    }
}
