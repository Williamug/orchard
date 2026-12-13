<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\Project;
use Orchard\DTO\RunningUpdate;
use Orchard\DTO\UpdateResult;
use Orchard\DTO\UpdateStatus;
use Orchard\Exception\OrchardException;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class UpdateOrchestrator
{
    private const SKIP_REASON_DIRTY         = 'DIRTY_GIT';
    private const SKIP_REASON_NO_REPO       = 'NOT_GIT_REPO';
    private const SKIP_REASON_BRANCH_EXISTS = 'BRANCH_EXISTS';
    private const FAIL_REASON_BRANCH        = 'BRANCH_FAILED';

    private const POLL_INTERVAL_MICROSECONDS = 20_000;
    private const PROGRESS_INTERVAL_SECONDS  = 0.1;

    public function __construct(
        private readonly GitGuard $gitGuard,
        private readonly ComposerRunner $composerRunner,
        private readonly GitBranchManager $branchManager,
        private readonly LockFileComparer $lockFiles,
    ) {}

    /**
     * Update projects in a pool of at most $parallel concurrent processes.
     *
     * Results are returned in the same order as $projects.
     *
     * @param list<Project> $projects
     * @param int           $timeout Seconds allowed per project, or 0 for no limit
     * @return list<UpdateResult>
     */
    public function run(
        array $projects,
        bool $dryRun = false,
        int $parallel = 1,
        ?string $autoBranchName = null,
        int $timeout = 0,
        ?UpdateListener $listener = null,
    ): array {
        $parallel = max(1, min($parallel, $this->getMaxParallel()));

        $queue     = $projects;
        $running   = [];
        $results   = [];
        $repoBlock = [];
        $reported  = 0.0;

        while ($queue !== [] || $running !== []) {
            while ($queue !== [] && count($running) < $parallel) {
                $index   = array_key_first($queue);
                $project = $queue[$index];
                unset($queue[$index]);

                $before  = $this->lockFiles->snapshot($project->path);
                $started = $this->start($project, $dryRun, $autoBranchName, $timeout, $repoBlock);

                if ($started instanceof UpdateResult) {
                    $results[$index] = $started;
                    $listener?->finished($started);
                } else {
                    $running[$index] = [
                        'project' => $project,
                        'process' => $started,
                        'start'   => microtime(true),
                        'before'  => $before,
                    ];
                }
            }

            foreach ($running as $index => $job) {
                $result = $this->poll($job['project'], $job['process'], $job['start'], $autoBranchName, $job['before']);

                if ($result !== null) {
                    $results[$index] = $result;
                    unset($running[$index]);
                    $listener?->finished($result);
                }
            }

            if ($listener !== null && microtime(true) - $reported >= self::PROGRESS_INTERVAL_SECONDS) {
                $listener->progress($this->describeRunning($running), count($results), count($projects));
                $reported = microtime(true);
            }

            if ($running !== []) {
                usleep(self::POLL_INTERVAL_MICROSECONDS);
            }
        }

        ksort($results);

        return array_values($results);
    }

    public function getMaxParallel(): int
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $cpuCores = (int) getenv('NUMBER_OF_PROCESSORS');
        } else {
            $cpuCores = (int) shell_exec('nproc 2>/dev/null || sysctl -n hw.ncpu 2>/dev/null');
        }

        return max(1, ($cpuCores ?: 4) * 2);
    }

    /**
     * @param list<UpdateResult> $results
     */
    public function hasFailed(array $results): bool
    {
        foreach ($results as $result) {
            if ($result->status === UpdateStatus::FAILED) {
                return true;
            }
        }

        return false;
    }

    /**
     * Start updating a project, or return its result if there is nothing to run.
     *
     * @param array<string, array{status: UpdateStatus, reason: string, error: string}|null> $repoBlock
     */
    private function start(
        Project $project,
        bool $dryRun,
        ?string $autoBranchName,
        int $timeout,
        array &$repoBlock,
    ): Process|UpdateResult {
        $branch = null;

        try {
            $root = $this->gitGuard->getRoot($project->path);

            if ($root === null) {
                return UpdateResult::skipped($project, self::SKIP_REASON_NO_REPO);
            }

            // Projects can share a repository. Prepare each one once, otherwise the
            // first project's update would make its siblings look dirty.
            if (!array_key_exists($root, $repoBlock)) {
                $repoBlock[$root] = $this->prepareRepository($root, $dryRun, $autoBranchName);
            }

            $block = $repoBlock[$root];

            if ($block !== null) {
                return $block['status'] === UpdateStatus::FAILED
                    ? UpdateResult::failed($project, $block['reason'], errorOutput: $block['error'])
                    : UpdateResult::skipped($project, $block['reason']);
            }

            if ($dryRun) {
                return UpdateResult::dryRun($project);
            }

            $branch  = $autoBranchName;
            $process = $this->composerRunner->createUpdateProcess($project->path, $timeout);
            $process->start();

            return $process;
        } catch (ProcessException $e) {
            return UpdateResult::failed(
                $project,
                'Could not start the update',
                errorOutput: $e->getMessage(),
                branch: $branch,
            );
        }
    }

    /**
     * Check that a repository is safe to update and put it on the update branch.
     *
     * @return array{status: UpdateStatus, reason: string, error: string}|null Why it is blocked, or null if ready
     */
    private function prepareRepository(string $root, bool $dryRun, ?string $autoBranchName): ?array
    {
        if (!$this->gitGuard->isClean($root)) {
            return $this->block(UpdateStatus::SKIPPED, self::SKIP_REASON_DIRTY);
        }

        // Already being on the update branch means an earlier run can be continued
        if ($autoBranchName === null || $this->branchManager->getCurrentBranch($root) === $autoBranchName) {
            return null;
        }

        if ($this->branchManager->branchExists($root, $autoBranchName)) {
            return $this->block(UpdateStatus::SKIPPED, self::SKIP_REASON_BRANCH_EXISTS);
        }

        if ($dryRun) {
            return null;
        }

        try {
            $this->branchManager->createBranch($root, $autoBranchName);
        } catch (OrchardException $e) {
            return $this->block(UpdateStatus::FAILED, self::FAIL_REASON_BRANCH, $e->getMessage());
        }

        return null;
    }

    /**
     * @return array{status: UpdateStatus, reason: string, error: string}
     */
    private function block(UpdateStatus $status, string $reason, string $error = ''): array
    {
        return ['status' => $status, 'reason' => $reason, 'error' => $error];
    }

    /**
     * @param array<int, array{project: Project, process: Process, start: float, before: array<string, string>}> $running
     * @return list<RunningUpdate>
     */
    private function describeRunning(array $running): array
    {
        return array_values(array_map(static function (array $job): RunningUpdate {
            // Composer reports what it is doing on stderr
            $lines = explode("\n", trim($job['process']->getErrorOutput()));

            return new RunningUpdate($job['project'], microtime(true) - $job['start'], trim(end($lines)));
        }, $running));
    }

    /**
     * Return the result of a running update, or null if it has not finished.
     *
     * @param array<string, string> $before Package versions before the update
     */
    private function poll(Project $project, Process $process, float $start, ?string $branch, array $before): ?UpdateResult
    {
        try {
            $process->checkTimeout();

            if ($process->isRunning()) {
                return null;
            }
        } catch (ProcessTimedOutException $e) {
            return UpdateResult::failed(
                $project,
                sprintf('Timed out after %ds', (int) $e->getExceededTimeout()),
                microtime(true) - $start,
                $process->getOutput(),
                $process->getErrorOutput(),
                $branch,
                $this->lockFiles->changesSince($before, $project->path),
            );
        }

        $duration = microtime(true) - $start;
        $changes  = $this->lockFiles->changesSince($before, $project->path);

        if ($process->isSuccessful()) {
            return UpdateResult::success($project, $duration, $process->getOutput(), $branch, $changes);
        }

        return UpdateResult::failed(
            $project,
            sprintf('Composer exited with code %d', $process->getExitCode() ?? 1),
            $duration,
            $process->getOutput(),
            $process->getErrorOutput(),
            $branch,
            $changes,
        );
    }
}
