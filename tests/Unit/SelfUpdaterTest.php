<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\DTO\Release;
use Orchard\Exception\OrchardException;
use Orchard\Service\SelfUpdater;
use PHPUnit\Framework\TestCase;

class SelfUpdaterTest extends TestCase
{
    private string $tmpDir;
    private string $target;
    private string $download;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/orchard_selfupdate_' . uniqid();
        mkdir($this->tmpDir);

        $this->target   = $this->tmpDir . '/orchard';
        $this->download = $this->tmpDir . '/download.phar';
        file_put_contents($this->target, 'old version');
        file_put_contents($this->download, 'new version');
        chmod($this->target, 0755);
        chmod($this->download, 0644);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->tmpDir . '/*') ?: []);
        rmdir($this->tmpDir);
    }

    public function testInstallsVerifiedDownload(): void
    {
        (new SelfUpdater())->install($this->release(hash('sha256', 'new version')), $this->target);

        self::assertStringEqualsFile($this->target, 'new version');

        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertTrue(is_executable($this->target));
        }

        self::assertFileDoesNotExist($this->target . '.tmp');
    }

    public function testKeepsCurrentVersionOnChecksumMismatch(): void
    {
        $this->assertInstallFails($this->release(hash('sha256', 'something else')), 'does not match its published checksum');
    }

    public function testKeepsCurrentVersionWhenDownloadFails(): void
    {
        unlink($this->download);

        $this->assertInstallFails($this->release(hash('sha256', 'new version')), 'Self-update failed');
    }

    private function assertInstallFails(Release $release, string $message): void
    {
        try {
            (new SelfUpdater())->install($release, $this->target);
            self::fail('Expected the update to fail.');
        } catch (OrchardException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }

        self::assertStringEqualsFile($this->target, 'old version');
        self::assertFileDoesNotExist($this->target . '.tmp');
    }

    private function release(string $sha256): Release
    {
        return new Release('1.2.0', 'file://' . $this->download, $sha256);
    }
}
