<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\Service\RelativeTime;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class RelativeTimeTest extends TestCase
{
    #[TestWith(['2026-12-15T08:00:00+00:00', 'today'])]
    #[TestWith(['2026-12-14T08:00:00+00:00', 'yesterday'])]
    #[TestWith(['2026-12-05T12:00:00+00:00', '10 days ago'])]
    #[TestWith(['2026-11-10T12:00:00+00:00', '5 weeks ago'])]
    #[TestWith(['2026-06-15T12:00:00+00:00', '6 months ago'])]
    #[TestWith(['2023-12-15T12:00:00+00:00', '3 years ago'])]
    #[TestWith(['2027-01-01T00:00:00+00:00', 'today'])]
    public function testSince(string $date, string $expected): void
    {
        self::assertSame($expected, RelativeTime::since($date, (int) strtotime('2026-12-15T12:00:00+00:00')));
    }

    public function testWithoutADate(): void
    {
        self::assertNull(RelativeTime::since(null));
        self::assertNull(RelativeTime::since('not a date'));
    }
}
