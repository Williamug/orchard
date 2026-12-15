<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\Service\CheckHistory;
use Orchard\Tests\RemovesDirectories;
use PHPUnit\Framework\TestCase;

class CheckHistoryTest extends TestCase
{
    use RemovesDirectories;

    public function testSavesAndLoadsAndKeepsProjectsThatWereNotFound(): void
    {
        $dir     = sys_get_temp_dir() . '/orchard_history_' . uniqid();
        $history = new CheckHistory($dir . '/.orchard/last-check.json');

        self::assertNull($history->load());

        $history->save(['/a' => ['name' => 'a', 'problems' => ['x' => ['text' => 'X', 'severity' => 'low']]]], null, 1_800_000_000);
        $first = $history->load();
        $history->save(['/b' => ['name' => 'b', 'problems' => []]], $first);
        $second = $history->load();

        self::assertSame(['/b', '/a'], array_keys($second['projects']));
        self::assertSame('X', $second['projects']['/a']['problems']['x']['text']);

        file_put_contents($history->path(), 'not json');
        self::assertNull($history->load());

        $this->removeDir($dir);
    }
}
