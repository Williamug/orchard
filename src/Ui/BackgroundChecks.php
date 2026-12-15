<?php

declare(strict_types=1);

namespace Orchard\Ui;

use Orchard\DTO\AuditResult;
use Orchard\DTO\NpmAuditResult;
use Orchard\DTO\OutdatedResult;
use Orchard\DTO\Project;
use Orchard\Service\AuditRunner;
use Orchard\Service\NpmAuditRunner;
use Orchard\Service\OutdatedRunner;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Looks for outdated and vulnerable packages without blocking the screen.
 */
class BackgroundChecks
{
    public const DEFAULT_PARALLEL = 4;

    /** @var list<array{Project, AuditRunner|OutdatedRunner|NpmAuditRunner}> */
    private array $queue = [];

    /** @var list<array{Project, AuditRunner|OutdatedRunner|NpmAuditRunner, Process}> */
    private array $running = [];

    /** @var list<array{Project, NpmAuditResult}> Results that needed no process */
    private array $ready = [];

    /**
     * @param NpmAuditRunner|null $npmRunner Also checks JavaScript packages, if npm is installed
     */
    public function __construct(
        private readonly OutdatedRunner $outdatedRunner,
        private readonly AuditRunner $auditRunner,
        private readonly int $parallel,
        private readonly int $timeout,
        private readonly ?NpmAuditRunner $npmRunner = null,
    ) {}

    /**
     * @return bool Whether npm will check the project too
     */
    public function add(Project $project): bool
    {
        $this->cancel($project);

        $this->queue[] = [$project, $this->auditRunner];
        $this->queue[] = [$project, $this->outdatedRunner];

        if ($this->npmRunner === null || !$this->npmRunner->applies($project)) {
            return false;
        }

        $skipped = $this->npmRunner->skipped($project);

        if ($skipped !== null) {
            $this->ready[] = [$project, $skipped];
        } else {
            $this->queue[] = [$project, $this->npmRunner];
        }

        return true;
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
        $this->ready   = array_values(array_filter($this->ready, $isOther));
    }

    public function stop(): void
    {
        foreach ($this->running as [, , $process]) {
            $process->stop(0);
        }

        $this->queue = $this->running = $this->ready = [];
    }

    /**
     * Number of checks that have not finished.
     */
    public function remaining(): int
    {
        return count($this->queue) + count($this->running) + count($this->ready);
    }

    /**
     * Collect finished checks and start the next ones.
     *
     * @return list<array{Project, AuditResult|OutdatedResult|NpmAuditResult}>
     */
    public function poll(): array
    {
        $finished    = $this->ready;
        $this->ready = [];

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
