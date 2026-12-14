<?php

declare(strict_types=1);

namespace Orchard\Ui;

use Orchard\DTO\AuditResult;
use Orchard\DTO\OutdatedResult;
use Orchard\DTO\Project;
use Orchard\Service\AuditRunner;
use Orchard\Service\OutdatedRunner;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Looks for outdated and vulnerable packages without blocking the screen.
 */
class BackgroundChecks
{
    public const DEFAULT_PARALLEL = 4;

    /** @var list<array{Project, AuditRunner|OutdatedRunner}> */
    private array $queue = [];

    /** @var list<array{Project, AuditRunner|OutdatedRunner, Process}> */
    private array $running = [];

    public function __construct(
        private readonly OutdatedRunner $outdatedRunner,
        private readonly AuditRunner $auditRunner,
        private readonly int $parallel,
        private readonly int $timeout,
    ) {}

    public function add(Project $project): void
    {
        $this->cancel($project);

        $this->queue[] = [$project, $this->auditRunner];
        $this->queue[] = [$project, $this->outdatedRunner];
    }

    /**
     * Drop the checks of a project, for example because an update is about to change it.
     */
    public function cancel(Project $project): void
    {
        $isOther = static fn (array $check) => $check[0]->path !== $project->path;

        foreach ($this->running as $check) {
            if (!$isOther($check)) {
                $check[2]->stop(0);
            }
        }

        $this->queue   = array_values(array_filter($this->queue, $isOther));
        $this->running = array_values(array_filter($this->running, $isOther));
    }

    public function stop(): void
    {
        foreach ($this->running as [, , $process]) {
            $process->stop(0);
        }

        $this->queue = $this->running = [];
    }

    /**
     * Number of checks that have not finished.
     */
    public function remaining(): int
    {
        return count($this->queue) + count($this->running);
    }

    /**
     * Collect finished checks and start the next ones.
     *
     * @return list<array{Project, AuditResult|OutdatedResult}>
     */
    public function poll(): array
    {
        $finished = [];

        foreach ($this->running as $index => [$project, $runner, $process]) {
            $timedOut = false;

            try {
                $process->checkTimeout();

                if ($process->isRunning()) {
                    continue;
                }
            } catch (ProcessTimedOutException) {
                $timedOut = true;
            }

            $finished[] = [$project, $runner->read($project, $process, $timedOut)];
            unset($this->running[$index]);
        }

        $this->running = array_values($this->running);

        while ($this->queue !== [] && count($this->running) < $this->parallel) {
            [$project, $runner] = array_shift($this->queue);

            $process = $runner->createProcess($project, $this->timeout);
            $process->start();
            $this->running[] = [$project, $runner, $process];
        }

        return $finished;
    }
}
