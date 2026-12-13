<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\DTO\OutdatedResult;
use Orchard\Service\OutdatedRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Puts a shell script named "composer" first in the PATH.
 */
class OutdatedRunnerTest extends TestCase
{
    private string $tmpDir;
    private string $path;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Needs a POSIX shell.');
        }

        $this->tmpDir = sys_get_temp_dir() . '/orchard_outdated_' . uniqid();
        mkdir($this->tmpDir);

        $this->path = (string) getenv('PATH');
        putenv('PATH=' . $this->tmpDir . PATH_SEPARATOR . $this->path);
    }

    protected function tearDown(): void
    {
        putenv('PATH=' . $this->path);
        @unlink($this->tmpDir . '/composer');
        rmdir($this->tmpDir);
    }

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
        file_put_contents($this->tmpDir . '/composer', "#!/bin/sh\n" . $script . "\n");
        chmod($this->tmpDir . '/composer', 0755);

        return (new OutdatedRunner())->check('app', $this->tmpDir, $timeout);
    }
}
