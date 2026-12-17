<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\Ui\Banner;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\StreamOutput;

class BannerTest extends TestCase
{
    /** A frame of another size would leave parts of the previous one on the screen */
    #[TestWith([0.0])]
    #[TestWith([0.3])]
    #[TestWith([1.0])]
    public function testEveryFrameHasTheSameSize(float $progress): void
    {
        $lines = $this->plain(Banner::frame($progress));

        self::assertCount(Banner::HEIGHT, $lines);

        foreach ($lines as $line) {
            self::assertSame(Banner::WIDTH, preg_match_all('/./u', $line));
        }
    }

    public function testTheLeafGrows(): void
    {
        $solid = fn (float $progress): int => substr_count(implode('', $this->plain(Banner::frame($progress))), '⣿');

        self::assertSame(0, $solid(0.0));
        self::assertGreaterThan(0, $solid(0.2));
        self::assertGreaterThan($solid(0.2), $solid(1.0));
    }

    public function testNothingIsDrawnWithoutATerminal(): void
    {
        $stream = fopen('php://memory', 'w+');
        Banner::show(new StreamOutput($stream, decorated: true));
        rewind($stream);

        self::assertSame('', stream_get_contents($stream));
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private function plain(array $lines): array
    {
        $formatter = new OutputFormatter(false);

        return array_map(static fn (string $line) => (string) $formatter->format($line), $lines);
    }
}
