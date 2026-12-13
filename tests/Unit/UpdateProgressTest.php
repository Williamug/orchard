<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\DTO\Project;
use Orchard\DTO\RunningUpdate;
use Orchard\DTO\UpdateResult;
use Orchard\Service\Reporter;
use Orchard\Service\UpdateProgress;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

class UpdateProgressTest extends TestCase
{
    public function testTerminalShowsRunningUpdates(): void
    {
        $output   = $this->terminal();
        $progress = new UpdateProgress($output, new Reporter());

        $progress->progress([new RunningUpdate($this->project('app-a'), 75.2, 'Updating <dependencies>')], 1, 3);

        $text = $this->read($output);
        self::assertStringContainsString('app-a 1m 15s', $text);
        self::assertStringContainsString('Updating <dependencies>', $text);
        self::assertStringContainsString('1 of 3 finished', $text);
    }

    public function testTerminalIsOnlyRedrawnWhenSomethingChanged(): void
    {
        $output   = $this->terminal();
        $progress = new UpdateProgress($output, new Reporter());

        $progress->progress([new RunningUpdate($this->project('app-a'), 1.1, '')], 0, 1);
        $before = $this->read($output);
        $progress->progress([new RunningUpdate($this->project('app-a'), 1.2, '')], 0, 1);

        self::assertSame($before, $this->read($output));
    }

    public function testLongActivityStaysOnOneLine(): void
    {
        $output   = $this->terminal();
        $progress = new UpdateProgress($output, new Reporter());

        $progress->progress([new RunningUpdate($this->project('app-a'), 1.0, str_repeat('x', 5000))], 0, 1);

        self::assertSame(2, substr_count($this->read($output), PHP_EOL));
    }

    public function testOtherOutputsOnlyGetResults(): void
    {
        $output   = new BufferedOutput();
        $progress = new UpdateProgress($output, new Reporter());

        $progress->progress([new RunningUpdate($this->project('app-a'), 1.0, 'Updating')], 0, 1);
        self::assertSame('', $output->fetch());

        $progress->finished(UpdateResult::success($this->project('app-a'), 1.0, ''));
        self::assertStringContainsString('app-a — success', $output->fetch());
    }

    private function terminal(): StreamOutput&ConsoleOutputInterface
    {
        return new class(fopen('php://memory', 'w+'), OutputInterface::VERBOSITY_NORMAL, true) extends StreamOutput implements ConsoleOutputInterface {
            private array $sections = [];

            public function getErrorOutput(): OutputInterface
            {
                return $this;
            }

            public function setErrorOutput(OutputInterface $error): void
            {
            }

            public function section(): ConsoleSectionOutput
            {
                return new ConsoleSectionOutput($this->getStream(), $this->sections, $this->getVerbosity(), true, $this->getFormatter());
            }
        };
    }

    private function read(StreamOutput $output): string
    {
        return (string) stream_get_contents($output->getStream(), offset: 0);
    }

    private function project(string $name): Project
    {
        return new Project($name, '/tmp/' . $name, null, null, true, true);
    }
}
