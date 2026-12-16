<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\Exception\OrchardException;
use Orchard\Service\MenuBarInstaller;
use Orchard\Tests\RemovesDirectories;
use PHPUnit\Framework\TestCase;

/**
 * With made-up releases and commands: nothing is downloaded, mounted or started.
 */
class MenuBarInstallerTest extends TestCase
{
    use RemovesDirectories;

    private const CONTENTS = 'the app';

    private string $dir;

    /** @var list<list<string>> */
    private array $commands = [];

    /** @var array<string, int> Exit codes by command name */
    private array $failing = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/orchard_menubar_' . uniqid();
        mkdir($this->dir . '/home', 0755, true);
        mkdir($this->dir . '/tmp');
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->dir);
    }

    public function testFindsTheFileForEachSystem(): void
    {
        $release = $this->installer('Darwin')->latest();

        self::assertSame(['version' => '0.2.0', 'url' => 'https://example.com/Orchard-macos.dmg', 'sha256' => hash('sha256', self::CONTENTS)], $release);
        self::assertSame('https://example.com/Orchard-linux.AppImage', $this->installer('Linux')->latest()['url']);
        self::assertSame('https://example.com/Orchard-windows-setup.exe', $this->installer('Windows')->latest()['url']);
        self::assertFalse($this->installer('FreeBSD')->isSupported());
    }

    public function testInstallsOnMacOs(): void
    {
        $installer = $this->installer('Darwin');
        $app       = $installer->install($installer->latest());
        $volume    = $this->commands[0][6];

        self::assertSame($this->dir . '/Applications/Orchard.app', $app);
        self::assertSame(['hdiutil', 'attach', '-nobrowse', '-readonly', '-noautoopen', '-mountpoint'], array_slice($this->commands[0], 0, 6));
        self::assertSame([
            ['pkill', '-x', 'orchard-desktop'],
            ['rm', '-rf', $app],
            ['ditto', $volume . '/Orchard.app', $app],
            ['hdiutil', 'detach', $volume, '-quiet'],
            ['open', $app],
        ], array_slice($this->commands, 1));
        self::assertSame([], glob($this->dir . '/tmp/*'));
    }

    public function testStartAtLoginFollowsTheApp(): void
    {
        mkdir($this->dir . '/home/Library/LaunchAgents', 0755, true);
        $plist = $this->dir . '/home/Library/LaunchAgents/Orchard.plist';
        file_put_contents($plist, '<array><string>/Users/me/build/Orchard.app/Contents/MacOS/orchard-desktop</string></array><key>RunAtLoad</key>');

        $installer = $this->installer('Darwin');
        $app       = $installer->install($installer->latest());

        self::assertSame('<array><string>' . $app . '/Contents/MacOS/orchard-desktop</string></array><key>RunAtLoad</key>', file_get_contents($plist));
    }

    public function testReplacesOnlyItsOwnApp(): void
    {
        mkdir($this->dir . '/Applications/Orchard.app/Contents', 0755, true);
        file_put_contents($this->dir . '/Applications/Orchard.app/Contents/Info.plist', '<key>CFBundleIdentifier</key><string>com.example.orchard</string>');
        $installer = $this->installer('Darwin');

        try {
            $installer->install($installer->latest());
            self::fail('Another app was replaced');
        } catch (OrchardException $e) {
            self::assertStringContainsString('is another app, so it was left alone', $e->getMessage());
        }

        self::assertSame([], $this->commands);
        self::assertSame([], glob($this->dir . '/tmp/*'));
    }

    public function testAFailedCopyStillDetachesTheDownload(): void
    {
        $this->failing = ['ditto' => 1];
        $installer     = $this->installer('Darwin');

        try {
            $installer->install($installer->latest());
            self::fail('The failure was not reported');
        } catch (OrchardException $e) {
            self::assertStringContainsString('ditto failed', $e->getMessage());
        }

        self::assertSame('detach', end($this->commands)[1]);
    }

    public function testRefusesADownloadThatDoesNotMatchItsChecksum(): void
    {
        $installer = $this->installer('Darwin');
        $release   = ['sha256' => str_repeat('0', 64)] + $installer->latest();

        $this->expectExceptionMessage('the download does not match its published checksum');

        try {
            $installer->install($release);
        } finally {
            self::assertSame([], $this->commands);
        }
    }

    public function testInstallsOnLinuxWithAMenuEntry(): void
    {
        $installer = $this->installer('Linux');
        $app       = $installer->install($installer->latest());

        self::assertSame($this->dir . '/home/.local/bin/orchard-menubar.AppImage', $app);
        self::assertSame(self::CONTENTS, file_get_contents($app));
        // Windows has no executable bit
        self::assertTrue(PHP_OS_FAMILY === 'Windows' || is_executable($app));
        self::assertStringContainsString('Exec="' . $app . '"', (string) file_get_contents($this->dir . '/home/.local/share/applications/orchard-menubar.desktop'));
        self::assertSame(['sh', '-c', 'nohup "$0" >/dev/null 2>&1 &', $app], end($this->commands));
        self::assertSame($app, $installer->installed());
    }

    public function testKnowsTheInstalledVersion(): void
    {
        self::assertNull($this->installer('Darwin')->installedVersion());
        mkdir($this->dir . '/Applications/Orchard.app/Contents', 0755, true);
        file_put_contents($this->dir . '/Applications/Orchard.app/Contents/Info.plist', "<key>CFBundleShortVersionString</key>\n\t<string>0.1.0</string>");
        self::assertSame('0.1.0', $this->installer('Darwin')->installedVersion());

        // Noted when installing, and forgotten when the AppImage is gone
        $linux = $this->installer('Linux');
        self::assertNull($linux->installedVersion());
        $linux->install($linux->latest(), start: false);
        self::assertSame('0.2.0', $linux->installedVersion());
        unlink($this->dir . '/home/.local/bin/orchard-menubar.AppImage');
        self::assertNull($linux->installedVersion());

        $windows = $this->installer('Windows');
        $windows->install($windows->latest());
        self::assertSame('0.2.0', $windows->installedVersion());
    }

    public function testRunsTheInstallerOnWindows(): void
    {
        $installer = $this->installer('Windows');
        $installer->install($installer->latest());

        self::assertCount(1, $this->commands);
        self::assertStringEndsWith('Orchard-windows-setup.exe', $this->commands[0][0]);
    }

    public function testRemovesTheAppAndItsStartAtLogin(): void
    {
        mkdir($this->dir . '/Applications/Orchard.app/Contents', 0755, true);
        file_put_contents($this->dir . '/Applications/Orchard.app/Contents/Info.plist', '<string>io.github.williamug.orchard-desktop</string>');
        mkdir($this->dir . '/home/Library/LaunchAgents', 0755, true);
        touch($this->dir . '/home/Library/LaunchAgents/Orchard.plist');

        $removed = $this->installer('Darwin')->remove();

        self::assertSame([$this->dir . '/Applications/Orchard.app', $this->dir . '/home/Library/LaunchAgents/Orchard.plist'], $removed);
        self::assertContains(['rm', '-rf', $this->dir . '/Applications/Orchard.app'], $this->commands);
        self::assertFileDoesNotExist($this->dir . '/home/Library/LaunchAgents/Orchard.plist');
        self::assertSame([], $this->installer('Linux')->remove());

        $this->expectExceptionMessage('Settings › Apps');
        $this->installer('Windows')->remove();
    }

    public function testAReleaseWithoutTheFile(): void
    {
        $installer = new MenuBarInstaller($this->dir . '/home', 'Darwin', fetchJson: static fn () => ['tag_name' => 'v0.1.0', 'assets' => []]);

        $this->expectExceptionMessage('release 0.1.0 has no Orchard-macos.dmg');
        $installer->latest();
    }

    private function installer(string $os): MenuBarInstaller
    {
        $assets = array_map(static fn (string $name) => [
            'name'                 => $name,
            'browser_download_url' => 'https://example.com/' . $name,
            'digest'               => 'sha256:' . hash('sha256', self::CONTENTS),
        ], ['Orchard-macos.dmg', 'Orchard-linux.AppImage', 'Orchard-windows-setup.exe', 'SHA256SUMS']);

        return new MenuBarInstaller(
            $this->dir . '/home',
            $os,
            run: function (array $command): array {
                $this->commands[] = $command;

                return [$this->failing[$command[0]] ?? 0, ''];
            },
            fetchJson: static fn (string $url) => ['tag_name' => 'v0.2.0', 'assets' => $assets],
            download: static fn (string $url, string $target) => file_put_contents($target, self::CONTENTS),
            applications: $this->dir . '/Applications',
            tmp: $this->dir . '/tmp',
        );
    }
}
