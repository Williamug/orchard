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
    public const SKIP_REASON_DIRTY          = 'DIRTY_GIT';
    public const SKIP_REASON_NO_REPO        = 'NOT_GIT_REPO';
    private const SKIP_REASON_BRANCH_EXISTS = 'BRANCH_EXISTS';
    private const SKIP_REASON_UNPUSHED_BASE = 'UNPUSHED_BASE';
    private const FAIL_REASON_BRANCH        = 'BRANCH_FAILED';

    private const POLL_INTERVAL_MICROSECONDS = 20_000;
    private const PROGRESS_INTERVAL_SECONDS  = 0.1;

    public function __construct(
        private readonly GitGuard $gitGuard,
        private readonly ComposerRunner $composerRunner,
        private readonly GitBranchManager $branchManager,
        private readonly LockFileComparer $lockFiles,
        private readonly ?WorktreeManager $worktrees = null,
        private readonly NpmUpdater $npmUpdater = new NpmUpdater(),
    ) {}

    /**
     * Update projects in a pool of at most $parallel concurrent processes.
     *
     * Results are returned in the same order as $projects.
     *
     * @param list<Project> $projects
     * @param int           $timeout Seconds allowed per update and per check, or 0 for no limit
     * @param array<string, list<string>> $packages Packages to update by project path. Other projects are updated fully.
     * @param list<string>  $checks Shell commands that must succeed after an update that changed something
     * @param bool          $trackFiles Record which files Composer changed
     * @param bool          $worktree Update in a separate copy of each repository, for a pull request into the
     *                                checked out branch. The project folder and its uncommitted changes stay untouched.
     * @param string|null   $base Branch for the pull request, instead of the checked out one
     * @param string|null   $npm  Also update npm packages after Composer: NpmUpdater::FIX or NpmUpdater::UPDATE
     * @param list<string>  $npmOnly Paths of projects where only npm needs to run
     * @param array<string, array{package: string, constraint: string, dev: bool}> $requires By project path: a constraint
     *                                to require with "composer require" instead of updating
     * @param bool          $onlyFixable If Composer blocks some of $packages, because they have no version without known
     *                                vulnerabilities, update the others
     * @param bool          $allowVulnerable Install vulnerable versions in projects where Composer finds no others
     * @return list<UpdateResult>
     */
    public function run(
        array $projects,
        bool $dryRun = false,
        int $parallel = 1,
        ?string $autoBranchName = null,
        int $timeout = 0,
        ?UpdateListener $listener = null,
        array $packages = [],
        array $checks = [],
        bool $trackFiles = false,
        bool $worktree = false,
        ?string $base = null,
        ?string $npm = null,
        array $npmOnly = [],
        array $requires = [],
        bool $onlyFixable = false,
        bool $allowVulnerable = false,
    ): array {
        if ($worktree && $this->worktrees === null) {
            throw new \LogicException('Updating in a separate copy needs a WorktreeManager');
        }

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

                $targets = $packages[$project->path] ?? [];
                $onlyNpm = $npm !== null && in_array($project->path, $npmOnly, true);
                $started = $this->start($project, $dryRun, $autoBranchName, $timeout, $targets, $worktree, $base, $repoBlock, $npm, $onlyNpm, $requires[$project->path] ?? null);

                if ($started instanceof UpdateResult) {
                    $results[$index] = $started->with(packages: $targets);
                    $listener?->finished($results[$index]);
                } else {
                    $running[$index] = [
                        'project'   => $project,
                        'process'   => $started['process'],
                        'path'      => $started['path'],
                        'start'     => microtime(true),
                        'before'    => $started['before'],
                        'npmBefore' => $started['npmBefore'],
                        // npm runs after Composer, or alone
                        'npm'       => $started['npm'],
                        'npmMode'   => $npm,
                        'npmAlone'  => $started['step'] === 'npm',
                        'npmFiles'  => null,
                        'step'      => $started['step'],
                        'warning'   => null,
                        'packages'  => $targets,
                        'check'     => null,
                        'checks'    => $checks,
                        'nested'    => $trackFiles ? $this->nestedProjects($project, $projects) : null,
                        'files'     => [],
                        'onlyFixable'     => $onlyFixable,
                        'allowVulnerable' => $allowVulnerable,
                        'isUpgrade'       => isset($requires[$project->path]),
                        'allowed'         => false,
                        'blocked'         => [],
                    ];
                }
            }

            foreach (array_keys($running) as $index) {
                $result = $this->poll($running[$index], $autoBranchName, $timeout);

                if ($result !== null) {
                    $results[$index] = $result->with(
                        packages: $running[$index]['packages'],
                        files: $running[$index]['files'],
                        workingCopy: $worktree ? $running[$index]['path'] : null,
                        blocked: $running[$index]['blocked'],
                        allowedVulnerable: $running[$index]['allowed'],
                    );
                    unset($running[$index]);
                    $listener?->finished($results[$index]);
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
     * @param list<string> $packages
     * @param array<string, array{status: UpdateStatus, reason: string, error: string}|null> $repoBlock
     * @param array{package: string, constraint: string, dev: bool}|null $require
     * @return UpdateResult|array{process: Process, path: string, before: array<string, string>, npmBefore: array<string, string>|null, npm: bool, step: string}
     */
    private function start(
        Project $project,
        bool $dryRun,
        ?string $autoBranchName,
        int $timeout,
        array $packages,
        bool $worktree,
        ?string $base,
        array &$repoBlock,
        ?string $npm,
        bool $onlyNpm,
        ?array $require = null,
    ): array|UpdateResult {
        $branch = null;

        try {
            $root = $this->gitGuard->getRoot($project->path);

            if ($root === null) {
                return UpdateResult::skipped($project, self::SKIP_REASON_NO_REPO);
            }

            // Projects can share a repository. Prepare each one once, otherwise the
            // first project's update would make its siblings look dirty.
            if (!array_key_exists($root, $repoBlock)) {
                $repoBlock[$root] = $worktree
                    ? $this->prepareWorktree($root, $dryRun, (string) $autoBranchName, $base, $timeout)
                    : $this->prepareRepository($root, $dryRun, $autoBranchName);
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

            $branch = $autoBranchName;
            $path   = $project->path;

            if ($worktree) {
                $path = $this->worktrees->pathFor($root, $project->path);

                if (!is_file($path . '/composer.json')) {
                    return UpdateResult::failed(
                        $project,
                        'Not on the remote',
                        errorOutput: 'The project is not on the remote branch that the pull request would be for. Push it first.',
                        branch: $branch,
                    );
                }

                $this->worktrees->copyEnvironment($project->path, $path);
            }

            $usesNpm = $npm !== null && $this->npmUpdater->applies($path);

            if ($onlyNpm && !$usesNpm) {
                return UpdateResult::success($project, 0.0, '', $branch);
            }

            $before    = $this->lockFiles->snapshot($path);
            $npmBefore = $usesNpm ? $this->lockFiles->npmSnapshot($path) : null;
            $process   = match (true) {
                $onlyNpm          => $this->npmUpdater->createProcess($path, (string) $npm, $timeout),
                $require !== null => $this->composerRunner->createRequireProcess($path, $require['package'], $require['constraint'], $require['dev'], $timeout),
                default           => $this->composerRunner->createUpdateProcess($path, $timeout, $packages),
            };
            $process->start();

            return [
                'process'   => $process,
                'path'      => $path,
                'before'    => $before,
                'npmBefore' => $npmBefore,
                'npm'       => $usesNpm && !$onlyNpm,
                'step'      => $onlyNpm ? 'npm' : 'composer',
            ];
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
     * @param list<Project> $projects
     * @return list<string> Directories of other projects inside $project, relative to it
     */
    private function nestedProjects(Project $project, array $projects): array
    {
        $prefix = rtrim($project->path, '/\\') . DIRECTORY_SEPARATOR;
        $nested = array_filter(
            array_column($projects, 'path'),
            static fn (string $path) => $path !== $project->path && str_starts_with($path, $prefix),
        );

        return array_values(array_map(
            static fn (string $path) => str_replace('\\', '/', substr($path, strlen($prefix))),
            $nested,
        ));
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
     * Check that a repository can get a pull request, and create a separate copy for the update.
     *
     * @return array{status: UpdateStatus, reason: string, error: string}|null Why it is blocked, or null if ready
     */
    private function prepareWorktree(string $root, bool $dryRun, string $branch, ?string $target, int $timeout): ?array
    {
        $base = $this->branchManager->getRemoteBase($root, $target);

        if ($base === null) {
            return $this->block(UpdateStatus::SKIPPED, self::SKIP_REASON_UNPUSHED_BASE);
        }

        // Continue on a branch of an earlier run, but never on someone else's
        if ($this->branchManager->branchExists($root, $branch) && !$this->branchManager->isOwnBranch($root, $branch)) {
            return $this->block(UpdateStatus::SKIPPED, self::SKIP_REASON_BRANCH_EXISTS);
        }

        if ($dryRun) {
            return null;
        }

        try {
            $this->worktrees->open($root, $branch, $base, $timeout);
        } catch (OrchardException|ProcessException $e) {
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
     * @param array<int, array{project: Project, process: Process, start: float, check: ?string, ...}> $running
     * @return list<RunningUpdate>
     */
    private function describeRunning(array $running): array
    {
        return array_values(array_map(static function (array $job): RunningUpdate {
            // Composer reports what it is doing on stderr
            $lines    = explode("\n", trim($job['process']->getErrorOutput()));
            $activity = match (true) {
                $job['check'] !== null => 'Checking: ' . $job['check'],
                $job['step'] === 'npm' => 'Running ' . NpmUpdater::command((string) $job['npmMode']),
                default                => trim(end($lines)),
            };

            return new RunningUpdate($job['project'], microtime(true) - $job['start'], $activity);
        }, $running));
    }

    /**
     * Try once more in a way that Composer accepts. It changes nothing when it refuses an update.
     *
     * @param array<string, mixed> $job
     * @return bool Whether another attempt was started
     */
    private function updateDespiteBlock(array &$job, string $message, int $timeout): bool
    {
        if ($job['allowVulnerable'] && !$job['allowed']) {
            $job['allowed'] = true;
            $job['process'] = $this->composerRunner->createUpdateProcess($job['path'], $timeout, $job['packages'], AdvisoryBlock::environment($message));
            $job['process']->start();

            return true;
        }

        $fixable = array_values(array_diff($job['packages'], $job['blocked']));

        if (!$job['onlyFixable'] || $job['allowed'] || $fixable === [] || count($fixable) === count($job['packages'])) {
            return false;
        }

        $job['packages'] = $fixable;
        $job['process']  = $this->composerRunner->createUpdateProcess($job['path'], $timeout, $fixable);
        $job['process']->start();

        return true;
    }

    /**
     * Return the result of a running update, or null if it has not finished.
     *
     * After a successful update that changed something, this starts the checks one by one.
     *
     * @param array{
     *     project: Project, process: Process, path: string, start: float, before: array<string, string>,
     *     npmBefore: array<string, string>|null, npm: bool, npmMode: string|null, npmAlone: bool,
     *     npmFiles: array<string, string|null>|null, step: string, warning: string|null,
     *     packages: list<string>, check: ?string, checks: list<string>,
     *     nested: list<string>|null, files: list<string>, onlyFixable: bool, allowVulnerable: bool, isUpgrade: bool,
     *     allowed: bool, blocked: list<string>
     * } $job
     */
    private function poll(array &$job, ?string $branch, int $timeout): ?UpdateResult
    {
        $project = $job['project'];
        $process = $job['process'];
        $check   = $job['check'];

        try {
            $process->checkTimeout();

            if ($process->isRunning()) {
                return null;
            }

            if ($check === null && $job['step'] === 'npm') {
                ['failure' => $failure, 'warning' => $job['warning']] = $this->npmUpdater->outcome($process, (string) $job['npmMode']);
            } else {
                $failure = match (true) {
                    $process->isSuccessful() => null,
                    $check !== null          => 'Check failed: ' . $check,
                    default                  => sprintf('Composer exited with code %d', $process->getExitCode() ?? 1),
                };
            }
        } catch (ProcessTimedOutException $e) {
            $seconds = (int) $e->getExceededTimeout();
            $failure = match (true) {
                $check !== null        => sprintf('Check timed out after %ds: %s', $seconds, $check),
                $job['step'] === 'npm' => sprintf('npm timed out after %ds', $seconds),
                default                => sprintf('Timed out after %ds', $seconds),
            };
        }

        $output  = $process->getOutput();
        $error   = $process->getErrorOutput();

        // All versions of a package are vulnerable, and Composer refuses to install them.
        // What stops an upgrade is often another package, which only Composer's own message names.
        if ($failure !== null && $check === null && !$job['isUpgrade'] && $job['step'] === 'composer' && ($blocked = AdvisoryBlock::packages($error . $output)) !== []) {
            $message        = $error . $output;
            $job['blocked'] = array_values(array_unique([...$job['blocked'], ...$blocked]));

            try {
                if ($this->updateDespiteBlock($job, $message, $timeout)) {
                    return null;
                }

                $failure = AdvisoryBlock::REASON;
                $error   = AdvisoryBlock::explain($message, $project);
            } catch (ProcessException $e) {
                $failure = 'Could not start the update';
                $error   = $e->getMessage();
            }
        }

        // npm runs once Composer has succeeded
        if ($failure === null && $job['npm']) {
            try {
                $job['npm']      = false;
                $job['step']     = 'npm';
                $job['npmFiles'] = $this->npmUpdater->saveFiles($job['path']);
                $job['process']  = $this->npmUpdater->createProcess($job['path'], (string) $job['npmMode'], $timeout);
                $job['process']->start();

                return null;
            } catch (ProcessException $e) {
                $failure = 'Could not start npm';
                $error   = $e->getMessage();
            }
        }

        // A failure of npm does not undo Composer's update, but none of npm's changes are kept
        if ($failure !== null && $check === null && $job['step'] === 'npm' && !$job['npmAlone']) {
            $this->npmUpdater->restoreFiles($job['path'], $job['npmFiles'] ?? []);

            $detail         = NpmUpdater::firstError($error);
            $job['warning'] = sprintf(
                'npm failed, so JavaScript packages were not updated: %s%s',
                $failure,
                $detail !== null ? ' (' . $detail . ')' : '',
            );
            $failure = null;
            $output  = '';
            $error   = '';
        }

        $changes = [
            ...$this->lockFiles->changesSince($job['before'], $job['path']),
            ...($job['npmBefore'] !== null ? $this->lockFiles->npmChangesSince($job['npmBefore'], $job['path']) : []),
        ];

        // Checks can leave files behind, so this must happen before they run
        if ($failure === null && $check === null && $job['nested'] !== null) {
            $files = $this->gitGuard->changedFiles($job['path'], $job['nested']);

            if ($files === null) {
                $failure = 'Could not list the changed files';
            }

            $job['files'] = $files ?? [];
        }

        if ($failure === null) {
            $next = $changes !== [] ? array_shift($job['checks']) : null;

            if ($next === null) {
                return UpdateResult::success($project, microtime(true) - $job['start'], $output, $branch, $changes)
                    ->with(warning: $job['warning']);
            }

            try {
                $job['check']   = $next;
                $job['process'] = Process::fromShellCommandline($next, $job['path'], timeout: $timeout ?: null);
                $job['process']->start();

                return null;
            } catch (ProcessException $e) {
                $failure = 'Check failed: ' . $next;
                $error   = $e->getMessage();
            }
        } elseif ($check !== null) {
            // Test runners report failures on stdout, so end with that
            $error = trim($error . "\n" . $output);
        }

        return UpdateResult::failed(
            $project,
            $failure,
            microtime(true) - $job['start'],
            $output,
            $error,
            $branch,
            $changes,
        );
    }
}
