<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\RunningUpdate;
use Orchard\DTO\UpdateResult;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Terminal;

/**
 * Prints each result as soon as it is known. In a terminal, the running updates
 * are also shown below the results, and redrawn in place.
 */
class UpdateProgress implements UpdateListener
{
    private readonly ?ConsoleSectionOutput $live;

    /** @var list<string> */
    private array $shown = [];

    public function __construct(
        private readonly OutputInterface $output,
        private readonly Reporter $reporter,
        private readonly Terminal $terminal = new Terminal(),
    ) {
        $this->live = $output instanceof ConsoleOutputInterface && $output->isDecorated()
            ? $output->section()
            : null;
    }

    public function progress(array $running, int $finished, int $total): void
    {
        if ($this->live === null) {
            return;
        }

        if ($running === []) {
            $this->clear();
            return;
        }

        $lines   = array_map($this->describe(...), $running);
        $lines[] = sprintf('  <comment>%d of %d finished</comment>', $finished, $total);

        // Redrawing only what changed avoids flicker
        if ($lines !== $this->shown) {
            $this->live->overwrite($lines);
            $this->shown = $lines;
        }
    }

    public function finished(UpdateResult $result): void
    {
        $this->clear();
        $this->reporter->renderUpdateResult($this->output, $result);
    }

    public function clear(): void
    {
        if ($this->shown !== []) {
            $this->live?->clear();
            $this->shown = [];
        }
    }

    private function describe(RunningUpdate $update): string
    {
        $seconds = (int) $update->seconds;
        $time    = $seconds >= 60 ? sprintf('%dm %02ds', intdiv($seconds, 60), $seconds % 60) : $seconds . 's';
        $title   = sprintf('  … %s %s', $update->project->name, $time);

        // Keep to one line, as Composer can print long ones
        $space    = $this->terminal->getWidth() - Helper::width($title) - 3;
        $activity = $space > 10 ? Helper::substr($update->activity, 0, $space) : '';

        return OutputFormatter::escape($title)
            . ($activity !== '' ? '  <fg=gray>' . OutputFormatter::escape($activity) . '</>' : '');
    }
}
