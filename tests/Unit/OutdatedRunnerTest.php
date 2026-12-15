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
        $result = $this->check('echo \'{"locked": [{"name": "psr/log", "version": "1.0"}]}\'');

        self::assertFalse($result->failed);
        self::assertSame([['name' => 'psr/log', 'version' => '1.0']], $result->packages);
    }

    public function testReturnsNothingWhenUpToDate(): void
    {
        $result = $this->check('echo \'{"locked": []}\'');

        self::assertFalse($result->failed);
        self::assertFalse($result->hasOutdated());
    }

    public function testWorksWithoutInstalledPackages(): void
    {
        $result = $this->check('case "$*" in *--locked*) echo \'{"locked": []}\' ;; *) echo "[]" ;; esac');

        self::assertFalse($result->failed);
    }

    public function testExplainsAMissingLockFile(): void
    {
        $result = $this->check('echo "A valid composer.json and composer.lock files is required" >&2; exit 1', lock: false);

        self::assertTrue($result->failed);
        self::assertSame('There is no composer.lock. Run "composer update" first.', $result->errorOutput);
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
            'composer error'  => ['echo "broken lock file" >&2; exit 1', 'broken lock file'],
            'unexpected text' => ['echo "hello"', 'unexpected response'],
            'no output'       => ['exit 0', 'unexpected response'],
            'timeout'         => ['exec sleep 10', 'Timed out after 1s', 1],
        ];
    }

    private function check(string $script, int $timeout = 0, bool $lock = true): OutdatedResult
    {
        $this->fakeComposer($script);

        if ($lock) {
            file_put_contents($this->tmpDir . '/composer.lock', '{"packages": []}');
        }

        return (new OutdatedRunner())->check(new Project('app', $this->tmpDir, null, null, false, false), $timeout);
    }
}
