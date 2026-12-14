<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\DTO\OutdatedResult;
use Orchard\DTO\Project;
use Orchard\Service\OutdatedRunner;
use Orchard\Tests\FakesComposer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\TestCase;

#[RequiresOperatingSystem('Linux|Darwin')]
class OutdatedRunnerTest extends TestCase
{
    use FakesComposer;

    public function testReturnsOutdatedPackages(): void
    {
        $result = $this->check('echo \'{"installed": [{"name": "psr/log", "version": "1.0"}]}\'');

        self::assertFalse($result->failed);
        self::assertSame([['name' => 'psr/log', 'version' => '1.0']], $result->packages);
    }

    public function testReturnsNothingWhenUpToDate(): void
    {
        $result = $this->check('echo \'{"installed": []}\'');

        self::assertFalse($result->failed);
        self::assertFalse($result->hasOutdated());
    }

    #[DataProvider('failures')]
    public function testReportsFailure(string $script, string $error, int $timeout = 0): void
    {
        $result = $this->check($script, $timeout);

        self::assertTrue($result->failed);
        self::assertStringContainsString($error, $result->errorOutput);
    }

    public static function failures(): array
    {
        return [
            'not installed'   => ['echo "No dependencies installed." >&2; echo "[]"', 'Dependencies are not installed'],
            'composer error'  => ['echo "broken lock file" >&2; exit 1', 'broken lock file'],
            'unexpected text' => ['echo "hello"', 'unexpected response'],
            'no output'       => ['exit 0', 'unexpected response'],
            'timeout'         => ['exec sleep 10', 'Timed out after 1s', 1],
        ];
    }

    private function check(string $script, int $timeout = 0): OutdatedResult
    {
        $this->fakeComposer($script);

        return (new OutdatedRunner())->check(new Project('app', $this->tmpDir, null, null, false, false), $timeout);
    }
}
