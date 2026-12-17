<?php

declare(strict_types=1);

namespace Orchard\Tests\Integration;

use Orchard\Command\CheckCommand;
use Orchard\Command\ScheduleCommand;
use Orchard\DTO\AuditResult;
use Orchard\DTO\NpmAuditResult;
use Orchard\DTO\Project;
use Orchard\DTO\SecurityFinding;
use Orchard\Service\AlertDetector;
use Orchard\Service\AuditRunner;
use Orchard\Service\CheckHistory;
use Orchard\Service\ConfigLoader;
use Orchard\Service\FolderSetup;
use Orchard\Service\GitGuard;
use Orchard\Service\LaravelDetector;
use Orchard\Service\LockFileComparer;
use Orchard\Service\Notifier;
use Orchard\Service\NpmAuditRunner;
use Orchard\Service\ProjectScanner;
use Orchard\Service\Reporter;
use Orchard\Service\Scheduler;
use Orchard\Tests\RemovesDirectories;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * "orchard check" with made-up audit results, and "orchard schedule" with a made-up crontab.
 */
class BackgroundCheckTest extends TestCase
{
    use RemovesDirectories;

    private string $tmpDir;

    /** @var array<string, list<SecurityFinding>> Findings by project name */
    private array $findings = [];

    /** @var list<array{string, string}> */
    private array $notifications = [];

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/orchard_check_' . uniqid();

        foreach (['api', 'shop'] as $name) {
            mkdir($this->tmpDir . '/fleet/' . $name, 0755, true);
            file_put_contents($this->tmpDir . "/fleet/$name/composer.json", '{"require": {"laravel/framework": "^13.0"}}');
        }
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    public function testFirstCheckSummarisesAndLaterChecksReportOnlyWhatIsNew(): void
    {
        $this->findings = ['api' => [$this->finding('laravel/framework', 'high', 'CVE-1')]];

        [$code, $display] = $this->check();
        self::assertSame(0, $code);
        self::assertStringContainsString('1 project(s) have known problems. Later checks report only new ones.', $display);
        self::assertSame([['Orchard is checking your projects', '1 of 2 project(s) need attention. From now on, you will hear about new problems only.']], $this->notifications);

        [$code, $display] = $this->check();
        self::assertSame(0, $code);
        self::assertStringContainsString('Nothing new since the last check.', $display);
        self::assertCount(1, $this->notifications);

        $this->findings['shop'] = [$this->finding('guzzlehttp/guzzle', 'critical', 'CVE-2')];
        [$code, $display] = $this->check();

        self::assertSame(1, $code);
        self::assertMatchesRegularExpression('~shop  \S+shop\n  critical vulnerability in guzzlehttp/guzzle~', str_replace(PHP_EOL, "\n", $display));
        self::assertSame(['Orchard: new problem', 'shop: critical vulnerability in guzzlehttp/guzzle'], $this->notifications[1]);
    }

    public function testJsonAndNoNotification(): void
    {
        $this->check();
        $this->findings = ['api' => [$this->finding('laravel/framework', 'medium', 'CVE-1')]];

        [, $display] = $this->check(['--json' => true, '--no-notify' => true]);
        $json = json_decode($display, true, flags: JSON_THROW_ON_ERROR);

        self::assertFalse($json['first_check']);
        self::assertSame(2, $json['projects']);
        self::assertFalse($json['notified']);
        self::assertSame('api', basename($json['alerts'][0]['path']));
        unset($json['alerts'][0]['path']);
        self::assertSame(['project' => 'api', 'severity' => 'medium', 'problems' => ['medium vulnerability in laravel/framework']], $json['alerts'][0]);
        self::assertCount(1, $this->notifications);
    }

    public function testJsonListsEveryProjectsProblemsMostSevereFirst(): void
    {
        $this->findings = [
            'api'  => [$this->finding('laravel/framework', 'medium', 'CVE-1'), $this->finding('guzzlehttp/guzzle', 'high', 'CVE-2')],
            'shop' => [$this->finding('symfony/mime', 'critical', 'CVE-3')],
        ];

        [, $display] = $this->check(['--json' => true, '--no-notify' => true]);
        $json = json_decode($display, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(1, $json['format']);
        self::assertSame(['shop', 'api'], array_column($json['problems'], 'name'));
        self::assertSame(['critical', 'high'], array_column($json['problems'], 'severity'));
        self::assertSame(
            ['type' => 'vulnerability', 'text' => 'high vulnerability in guzzlehttp/guzzle', 'severity' => 'high', 'manager' => 'composer', 'package' => 'guzzlehttp/guzzle'],
            $json['problems'][1]['problems'][0],
        );
        self::assertSame('laravel/framework', $json['problems'][1]['problems'][1]['package']);
    }

    public function testLastShowsTheSavedResultWithoutChecking(): void
    {
        [, $display] = $this->check(['--last' => true, '--json' => true]);
        self::assertSame(['format' => 1, 'checked_at' => null, 'projects' => 0, 'with_problems' => 0, 'problems' => []], json_decode($display, true));
        self::assertStringContainsString('No check has run yet.', $this->check(['--last' => true])[1]);

        $this->findings = ['api' => [$this->finding('laravel/framework', 'high', 'CVE-1')]];
        $this->check();

        // Found by the last check, not by this one
        $this->findings = [];
        $this->removeDir($this->tmpDir . '/fleet/shop');

        [$code, $display] = $this->check(['--last' => true, '--json' => true]);
        $json = json_decode($display, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(0, $code);
        self::assertSame(1, $json['projects']);
        self::assertSame(['api'], array_column($json['problems'], 'name'));
        self::assertNotNull($json['checked_at']);
        self::assertCount(1, $this->notifications);

        [, $display] = $this->check(['--last' => true]);
        self::assertMatchesRegularExpression('~1 of 1 project\(s\) need attention.*\n\n?.*api  \S+api\n  high vulnerability in laravel/framework~s', str_replace(PHP_EOL, "\n", $display));
    }

    // Windows quotes shell arguments differently, and never uses cron
    #[RequiresOperatingSystem('Linux|Darwin')]
    public function testScheduleInstallsTheCheckWithThePathAndOptions(): void
    {
        $crontab = '';
        [$code, $display] = $this->schedule(['--time' => '7:30', '--path' => $this->tmpDir . '/fleet', '--no-npm' => true], $crontab);

        self::assertSame(0, $code);
        self::assertStringContainsString('Done. Orchard will check your projects every day at 07:30.', $display);
        self::assertStringContainsString("'/opt/orchard' 'check' '--no-ansi' '--path=" . realpath($this->tmpDir . '/fleet') . "' '--no-npm'", $crontab);
        self::assertStringStartsWith('30 7 * * * ', $crontab);

        [, $display] = $this->schedule([], $crontab);
        self::assertStringContainsString('Tell Orchard where your projects are first', $display);

        [$code, $display] = $this->schedule(['--time' => '25:00'], $crontab);
        self::assertSame(2, $code);
        self::assertStringContainsString('--time must be a time of day', $display);

        [, $display] = $this->schedule(['--remove' => true], $crontab);
        self::assertStringContainsString('The daily check is stopped.', $display);
        self::assertSame('', $crontab);
    }

    /**
     * @param array<string, mixed> $options
     * @return array{int, string}
     */
    private function check(array $options = []): array
    {
        $test   = $this;
        $audits = new class (new LockFileComparer(), $test) extends AuditRunner {
            public function __construct(LockFileComparer $lockFiles, private readonly BackgroundCheckTest $test)
            {
                parent::__construct($lockFiles);
            }

            public function check(Project $project, int $timeout = 0): AuditResult
            {
                return new AuditResult($project, $this->test->findingsFor($project->name));
            }
        };
        $npm = new class () extends NpmAuditRunner {
            public function isAvailable(): bool
            {
                return false;
            }

            public function check(Project $project, int $timeout = 0): NpmAuditResult
            {
                return new NpmAuditResult($project);
            }
        };
        $notifier = new class ($test) extends Notifier {
            public function __construct(private readonly BackgroundCheckTest $test)
            {
                parent::__construct();
            }

            public function notify(string $title, string $message): bool
            {
                $this->test->notified($title, $message);

                return true;
            }
        };

        $command = new CheckCommand(
            new ConfigLoader($this->tmpDir),
            new ProjectScanner(new LaravelDetector(), new GitGuard()),
            new Reporter(),
            $audits,
            $npm,
            new AlertDetector(),
            new CheckHistory($this->tmpDir . '/.orchard/last-check.json'),
            $notifier,
        );

        $tester = new CommandTester($command);
        $code   = $tester->execute(['--path' => $this->tmpDir . '/fleet', ...$options]);

        return [$code, $tester->getDisplay()];
    }

    /**
     * @param array<string, mixed> $options
     * @return array{int, string}
     */
    private function schedule(array $options, string &$crontab): array
    {
        $scheduler = new Scheduler($this->tmpDir, 'Linux', static function (array $command, ?string $input) use (&$crontab): array {
            return match ($command[0] . ' ' . $command[1]) {
                'crontab -l' => $crontab === '' ? [1, ''] : [0, $crontab],
                'crontab -'  => [0, (string) ($crontab = (string) $input) === '' ? '' : ''],
                default      => [0, ''],
            };
        }, ['PATH' => '/usr/bin']);

        $loader = new ConfigLoader($this->tmpDir);
        $setup  = new FolderSetup($loader, new ProjectScanner(new LaravelDetector(), new GitGuard()));
        $tester = new CommandTester(new ScheduleCommand($loader, $setup, $scheduler, new Notifier('Linux'), '/opt/orchard'));
        $code   = $tester->execute($options);

        return [$code, $tester->getDisplay()];
    }

    /**
     * @return list<SecurityFinding>
     */
    public function findingsFor(string $name): array
    {
        return $this->findings[$name] ?? [];
    }

    public function notified(string $title, string $message): void
    {
        $this->notifications[] = [$title, $message];
    }

    private function finding(string $package, string $severity, string $id): SecurityFinding
    {
        return new SecurityFinding($package, '1.0.0', $severity, 'A problem', $id, null, null);
    }
}
