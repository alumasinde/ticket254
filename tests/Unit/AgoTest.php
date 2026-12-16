<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Ago;
use PHPUnit\Framework\TestCase;

final class AgoTest extends TestCase
{
    public function test_it_gives_short_relative_ages(): void
    {
        $now = strtotime('2026-12-16 12:00:00 UTC');

        $this->assertSame('just now', Ago::format('2026-12-16 11:59:30', $now));
        $this->assertSame('5 min ago', Ago::format('2026-12-16T11:55:00Z', $now));
        $this->assertSame('3 h ago', Ago::format('2026-12-16 09:00:00', $now));
        $this->assertSame('2 d ago', Ago::format('2026-12-14 12:00:00', $now));
        $this->assertSame('1 Oct 2026', Ago::format('2026-10-01 12:00:00', $now));
        $this->assertSame('', Ago::format(null, $now));
    }
}
