<?php

declare(strict_types=1);

namespace Orchard\Tests\Integration;

use Orchard\Command\MenuBarCommand;
use Orchard\Service\MenuBarInstaller;
use Orchard\Service\Scheduler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * "orchard menubar" with a made-up installer.
 */
class MenuBarCommandTest extends TestCase
{
    public function testInstallsAndWarnsAboutTheDailyCheck(): void
    {
        $tester = $this->tester(scheduled: true);

        self::assertSame(0, $tester->execute([]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('Downloading and verifying version 0.2.0…', $display);
        self::assertStringContainsString('✔ Installed Orchard 0.2.0: /Applications/Orchard.app', $display);
        self::assertStringContainsString('run "orchard schedule --remove" to keep only the app', $display);

        $tester = $this->tester(scheduled: false, installed: '/Applications/Orchard.app');
        $tester->execute(['--no-start' => true]);
        self::assertStringContainsString('✔ Updated to Orchard 0.2.0', $tester->getDisplay());
        self::assertStringNotContainsString('orchard schedule', $tester->getDisplay());
    }

    public function testRemoves(): void
    {
        $tester = $this->tester(scheduled: false);

        $tester->execute(['action' => 'remove']);
        self::assertStringContainsString('Removed /Applications/Orchard.app', $tester->getDisplay());

        self::assertSame(1, $tester->execute(['action' => 'uninstall']));
        self::assertStringContainsString('Unknown action "uninstall"', $tester->getDisplay());
    }

    public function testDoesNothingWhenTheLatestIsInstalled(): void
    {
        $tester = $this->tester(scheduled: false, installed: '/Applications/Orchard.app', version: '0.2.0');

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('✔ Orchard 0.2.0 is installed, which is the latest version.', $tester->getDisplay());
        self::assertStringNotContainsString('Downloading', $tester->getDisplay());

        $tester->execute(['--force' => true]);
        self::assertStringContainsString('✔ Updated to Orchard 0.2.0', $tester->getDisplay());

        $tester = $this->tester(scheduled: false, installed: '/Applications/Orchard.app', version: '0.1.0');
        $tester->execute([]);
        self::assertStringContainsString('✔ Updated from 0.1.0 to Orchard 0.2.0', $tester->getDisplay());
    }

    private function tester(bool $scheduled, ?string $installed = null, ?string $version = null): CommandTester
    {
        $installer = new class ($installed, $version) extends MenuBarInstaller {
            public function __construct(private readonly ?string $current, private readonly ?string $version)
            {
                parent::__construct(sys_get_temp_dir(), 'Darwin');
            }

            public function latest(): array
            {
                return ['version' => '0.2.0', 'url' => 'https://example.com/Orchard-macos.dmg', 'sha256' => str_repeat('a', 64)];
            }

            public function install(array $release, bool $start = true): string
            {
                return '/Applications/Orchard.app';
            }

            public function installed(): ?string
            {
                return $this->current;
            }

            public function installedVersion(): ?string
            {
                return $this->version;
            }

            public function remove(): array
            {
                return ['/Applications/Orchard.app'];
            }
        };
        $scheduler = new class ($scheduled) extends Scheduler {
            public function __construct(private readonly bool $scheduled)
            {
                parent::__construct(sys_get_temp_dir(), 'Darwin');
            }

            public function installed(): ?string
            {
                return $this->scheduled ? 'launchd' : null;
            }
        };

        return new CommandTester(new MenuBarCommand($installer, $scheduler));
    }
}
