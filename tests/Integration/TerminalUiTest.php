<?php

declare(strict_types=1);

namespace Orchard\Tests\Integration;

use Orchard\Application;
use Orchard\Service\AuditRunner;
use Orchard\Service\ComposerRunner;
use Orchard\Service\ConfigLoader;
use Orchard\Service\GitBranchManager;
use Orchard\Service\GitGuard;
use Orchard\Service\LaravelDetector;
use Orchard\Service\LockFileComparer;
use Orchard\Service\OutdatedRunner;
use Orchard\Service\ProjectScanner;
use Orchard\Service\UpdateOrchestrator;
use Orchard\Tests\FakesComposer;
use Orchard\Ui\BackgroundChecks;
use Orchard\Ui\Dashboard;
use Orchard\Ui\Key;
use Orchard\Ui\Screen;
use Orchard\Ui\TerminalUi;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Process\Process;

/**
 * Runs the real loop, updates and checks. Only the terminal and composer are replaced.
 */
#[RequiresOperatingSystem('Linux|Darwin')]
class TerminalUiTest extends TestCase
{
    use FakesComposer;

    private const COMPOSER = <<<'SH'
        case "$1" in
            audit) grep -q '"1.0"' composer.lock \
                && echo '{"advisories": {"acme/lib": [{"title": "Flaw", "severity": "high"}]}}' \
                || echo '{"advisories": []}' ;;
            outdated) echo '{"installed": []}' ;;
            update) echo "$*" >> ../../calls; [ -f slow ] && exec sleep 20
                sed 's/"1.0"/"2.0"/' composer.lock > new && mv new composer.lock ;;
        esac
        SH;

    public function testSecurityUpdateFromStartToFinish(): void
    {
        $this->createProject('app');

        $frames = $this->play([
            ['1 (high)', 's'],
            ['→ app  acme/lib', Key::ENTER],
            ['✔ 1 updated', Key::ENTER],
            // Checked again after the update
            ['none      none            ✔ updated', 'q'],
        ]);

        self::assertStringContainsString('1.0 → 2.0', $frames);
        self::assertMatchesRegularExpression('~ acme/lib\n$~', (string) file_get_contents($this->tmpDir . '/calls'));
    }

    public function testStoppedUpdateEndsComposerAndKeepsTheScreen(): void
    {
        $this->createProject('app', slow: true);
        $start = microtime(true);

        $this->play([
            ['◻ app', 'u'],
            ['Update 1 project(s)?', Key::ENTER],
            ['… app', Key::CTRL_C],
            ['Press Ctrl+C again', Key::CTRL_C],
            ['Stopped. Look for unfinished changes in app.', Key::ENTER],
            ['◻ app', 'q'],
        ]);

        self::assertLessThan(15, microtime(true) - $start);
    }

    public function testNeedsATerminal(): void
    {
        $application = new Application(new ConfigLoader(null));
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);

        self::assertSame(2, $tester->run(['command' => 'ui', '--path' => $this->tmpDir]));
        self::assertStringContainsString('needs an interactive terminal', $tester->getDisplay());
    }

    /**
     * Press each key once its text is on the screen.
     *
     * @param list<array{string, string}> $steps
     * @return string Everything that was shown
     */
    private function play(array $steps): string
    {
        $screen = new class ($steps) extends Screen {
            public string $shown  = '';
            public bool $isClosed = false;
            private string $frame = '';
            private float $deadline;

            public function __construct(private array $steps)
            {
                parent::__construct(new NullOutput());
                $this->deadline = microtime(true) + 15;
            }

            public function open(): void {}

            public function close(): void
            {
                $this->isClosed = true;
            }

            public function size(): array
            {
                return [100, 20];
            }

            public function draw(array $lines): void
            {
                $this->frame  = (string) (new OutputFormatter())->format(implode("\n", $lines));
                $this->shown .= $this->frame;
            }

            public function readKeys(float $seconds): array
            {
                usleep((int) ($seconds * 1_000_000));

                if (microtime(true) > $this->deadline) {
                    throw new \RuntimeException(sprintf('"%s" did not appear in:%s%s', $this->steps[0][0], "\n", $this->frame));
                }

                return str_contains($this->frame, $this->steps[0][0]) ? [array_shift($this->steps)[1]] : [];
            }
        };

        $gitGuard  = new GitGuard();
        $lockFiles = new LockFileComparer();
        $scanner   = new ProjectScanner(new LaravelDetector(), $gitGuard);

        (new TerminalUi(
            $screen,
            new Dashboard($scanner->scan($this->tmpDir . '/fleet')),
            new BackgroundChecks(new OutdatedRunner(), new AuditRunner($lockFiles), 4, 0),
            new UpdateOrchestrator($gitGuard, new ComposerRunner(), new GitBranchManager(), $lockFiles),
            $scanner,
            2,
            0,
        ))->run();

        self::assertTrue($screen->isClosed);

        return $screen->shown;
    }

    private function createProject(string $name, bool $slow = false): void
    {
        $path = $this->tmpDir . '/fleet/' . $name;
        mkdir($path, 0755, true);
        file_put_contents($path . '/composer.json', '{"require": {"laravel/framework": "^12.0", "acme/lib": "*"}}');
        file_put_contents($path . '/composer.lock', '{"packages": [{"name": "acme/lib", "version": "1.0"}]}');

        if ($slow) {
            touch($path . '/slow');
        }

        $this->fakeComposer(self::COMPOSER);

        foreach ([
            ['init'],
            ['add', '.'],
            ['-c', 'user.name=Orchard', '-c', 'user.email=test@orchard.dev', 'commit', '-m', 'Initial'],
        ] as $arguments) {
            (new Process(['git', ...$arguments], $path))->mustRun();
        }
    }
}
