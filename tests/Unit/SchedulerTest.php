<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\Exception\OrchardException;
use Orchard\Service\Scheduler;
use Orchard\Tests\RemovesDirectories;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\TestCase;

class SchedulerTest extends TestCase
{
    use RemovesDirectories;

    private const COMMAND = ['/usr/bin/php', '/home/me/bin/orchard', 'check', '--path=/home/me/my sites'];
    private const ENVIRONMENT = ['PATH' => '/usr/local/bin:/usr/bin', 'HOME' => '/home/me', 'DBUS_SESSION_BUS_ADDRESS' => 'unix:path=/run/user/1000/bus'];

    private string $home;

    /** @var list<array{list<string>, ?string}> */
    private array $calls = [];

    private string $crontab = '';

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/orchard_schedule_' . uniqid();
        mkdir($this->home, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->home);
    }

    public function testMacOsInstallsALaunchAgentAndReplacesAnEarlierOne(): void
    {
        $scheduler = $this->scheduler('Darwin');
        $where     = $scheduler->install(self::COMMAND, 9, 5);
        // The source can have Windows line endings
        $plist     = str_replace("\r\n", "\n", (string) file_get_contents($where));

        self::assertSame($this->home . '/Library/LaunchAgents/io.github.williamug.orchard.plist', $where);
        self::assertStringContainsString("<string>--path=/home/me/my sites</string>", $plist);
        self::assertStringContainsString("<key>Hour</key>\n        <integer>9</integer>", $plist);
        self::assertStringContainsString("<key>PATH</key>\n        <string>/usr/local/bin:/usr/bin</string>", $plist);
        self::assertStringContainsString($this->home . '/.orchard/check.log', $plist);
        // Without the posix extension, the user id comes from "id -u" first
        $launchctl = array_values(array_filter($this->calls, static fn (array $call) => $call[0][0] === 'launchctl'));
        self::assertSame(['launchctl', 'bootout'], array_slice($launchctl[0][0], 0, 2));
        self::assertSame(['launchctl', 'bootstrap'], array_slice($launchctl[1][0], 0, 2));
        self::assertTrue($scheduler->catchesUp());
        self::assertSame($where, $scheduler->installed());

        self::assertTrue($scheduler->remove());
        self::assertNull($scheduler->installed());
        self::assertFalse($scheduler->remove());
    }

    public function testMacOsReportsWhenLaunchdRefuses(): void
    {
        $this->expectException(OrchardException::class);
        $this->expectExceptionMessage('Could not set up the daily check: Bootstrap failed');

        $this->scheduler('Darwin', fail: 'bootstrap')->install(self::COMMAND, 9, 0);
    }

    // Windows quotes shell arguments differently, and never uses cron
    #[RequiresOperatingSystem('Linux|Darwin')]
    public function testLinuxAddsOneCronLineAndKeepsTheUsersOwn(): void
    {
        $this->crontab = "0 1 * * * backup.sh\n";
        $scheduler     = $this->scheduler('Linux');

        $scheduler->install(self::COMMAND, 18, 30);
        $scheduler->install(self::COMMAND, 7, 0);
        $lines = explode("\n", trim($this->crontab));

        self::assertCount(2, $lines);
        self::assertSame('0 1 * * * backup.sh', $lines[0]);
        self::assertStringStartsWith("0 7 * * * PATH='/usr/local/bin:/usr/bin' HOME='/home/me' DBUS_SESSION_BUS_ADDRESS='unix:path=/run/user/1000/bus' '/usr/bin/php' '/home/me/bin/orchard' 'check' '--path=/home/me/my sites' >> ", $lines[1]);
        self::assertStringEndsWith(' 2>&1 # orchard check', $lines[1]);
        self::assertSame('your crontab', $scheduler->installed());
        self::assertFalse($scheduler->catchesUp());

        self::assertTrue($scheduler->remove());
        self::assertSame("0 1 * * * backup.sh\n", $this->crontab);
        self::assertFalse($scheduler->remove());
    }

    public function testWindowsCreatesAScheduledTask(): void
    {
        $scheduler = $this->scheduler('Windows');

        self::assertSame('Task Scheduler: Orchard check', $scheduler->install(['C:\php\php.exe', 'C:\tools\orchard.phar', 'check'], 8, 15));
        self::assertSame(
            ['schtasks', '/Create', '/F', '/SC', 'DAILY', '/TN', 'Orchard check', '/ST', '08:15', '/TR', '"C:\php\php.exe" "C:\tools\orchard.phar" "check"'],
            $this->calls[0][0],
        );

        $scheduler->remove();
        self::assertSame(['schtasks', '/Delete', '/F', '/TN', 'Orchard check'], $this->calls[1][0]);
    }

    private function scheduler(string $os, ?string $fail = null): Scheduler
    {
        return new Scheduler($this->home, $os, function (array $command, ?string $input) use ($fail): array {
            $this->calls[] = [$command, $input];

            if ($fail !== null && in_array($fail, $command, true)) {
                return [5, 'Bootstrap failed'];
            }

            return match ($command[0] . ' ' . ($command[1] ?? '')) {
                'crontab -l' => $this->crontab === '' ? [1, 'no crontab'] : [0, $this->crontab],
                'crontab -'  => [0, (string) ($this->crontab = (string) $input) === '' ? '' : ''],
                default      => [0, ''],
            };
        }, self::ENVIRONMENT);
    }
}
