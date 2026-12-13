<?php

declare(strict_types=1);

namespace Orchard\Tests\Integration;

use Orchard\DTO\Project;
use Orchard\DTO\UpdateResult;
use Orchard\DTO\UpdateStatus;
use Orchard\Service\ComposerRunner;
use Orchard\Service\GitBranchManager;
use Orchard\Service\GitGuard;
use Orchard\Service\UpdateOrchestrator;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Runs against real git repositories and real processes. Only the composer
 * command is replaced, by a PHP script chosen per project.
 */
class UpdateOrchestratorTest extends TestCase
{
    private const BRANCH = 'chore/orchard-update-2026-02-19';

    private string $tmpDir;
    private UpdateOrchestrator $orchestrator;

    /** @var array<string, string> PHP code to run instead of composer, by project name */
    private array $scripts = [];

    /** @var list<string> Names of the projects composer was prepared for */
    private array $updated = [];

    private ?float $timeout = null;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/orchard_update_' . uniqid();
        mkdir($this->tmpDir, 0755, true);

        $composer = $this->createStub(ComposerRunner::class);
        $composer->method('createUpdateProcess')->willReturnCallback(function (string $path): Process {
            $name            = basename($path);
            $this->updated[] = $name;

            return new Process([PHP_BINARY, '-r', $this->scripts[$name] ?? ''], $path, timeout: $this->timeout);
        });

        $this->orchestrator = new UpdateOrchestrator(new GitGuard(), $composer, new GitBranchManager());
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->tmpDir]))->run();
    }

    public function testSkipsDirtyRepository(): void
    {
        $project = $this->createProject('app');
        touch($project->path . '/uncommitted.txt');

        $this->assertResult(UpdateStatus::SKIPPED, 'DIRTY_GIT', $this->orchestrator->run([$project])[0]);
        self::assertSame([], $this->updated);
    }

    public function testSkipsNonGitRepository(): void
    {
        $project = $this->createProject('app', git: false);

        $this->assertResult(UpdateStatus::SKIPPED, 'NOT_GIT_REPO', $this->orchestrator->run([$project])[0]);
        self::assertSame([], $this->updated);
    }

    public function testSkipsExcludedProject(): void
    {
        $results = $this->orchestrator->run([$this->createProject('legacy-app')], exclude: ['legacy-app']);

        $this->assertResult(UpdateStatus::SKIPPED, 'EXCLUDED', $results[0]);
        self::assertSame([], $this->updated);
    }

    public function testSuccessfulUpdate(): void
    {
        $results = $this->orchestrator->run([$this->createProject('app')]);

        $this->assertResult(UpdateStatus::SUCCESS, null, $results[0]);
        self::assertNull($results[0]->branch);
        self::assertFalse($this->orchestrator->hasFailed($results));
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function testFailureIsReportedAndDoesNotStopOthers(int $parallel): void
    {
        $this->scripts['app-a'] = 'fwrite(STDERR, "conflict"); exit(2);';

        $results = $this->orchestrator->run(
            [$this->createProject('app-a'), $this->createProject('app-b')],
            parallel: $parallel,
        );

        $this->assertResult(UpdateStatus::FAILED, 'Composer exited with code 2', $results[0]);
        self::assertSame('conflict', $results[0]->errorDetail());
        $this->assertResult(UpdateStatus::SUCCESS, null, $results[1]);
        self::assertTrue($this->orchestrator->hasFailed($results));
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function testTimeoutFailsOnlyTheSlowProject(int $parallel): void
    {
        $this->timeout          = 1.0;
        $this->scripts['app-a'] = 'sleep(10);';

        $results = $this->orchestrator->run(
            [$this->createProject('app-a'), $this->createProject('app-b')],
            parallel: $parallel,
        );

        $this->assertResult(UpdateStatus::FAILED, 'Timed out after 1s', $results[0]);
        self::assertLessThan(5.0, $results[0]->duration);
        $this->assertResult(UpdateStatus::SUCCESS, null, $results[1]);
    }

    public function testProcessThatCannotStartFailsOnlyThatProject(): void
    {
        $missing = new Project('gone', $this->tmpDir . '/gone', null, null, true, true);

        $results = $this->orchestrator->run([$missing, $this->createProject('app-b')]);

        self::assertSame(UpdateStatus::FAILED, $results[0]->status);
        self::assertNotSame('', $results[0]->errorDetail());
        $this->assertResult(UpdateStatus::SUCCESS, null, $results[1]);
    }

    public function testSequentialRunsNeverOverlap(): void
    {
        $this->scripts['app-a'] = 'usleep(300000); touch("../a-finished");';
        $this->scripts['app-b'] = 'exit(file_exists("../a-finished") ? 0 : 1);';

        $results = $this->orchestrator->run([$this->createProject('app-a'), $this->createProject('app-b')]);

        $this->assertResult(UpdateStatus::SUCCESS, null, $results[1]);
    }

    public function testFreeSlotIsReusedAndResultsKeepInputOrder(): void
    {
        // app-a only finishes once app-c has run, so a batch of two would never complete
        $this->timeout          = 10.0;
        $this->scripts['app-a'] = 'while (!file_exists("../c-ran")) { usleep(10000); clearstatcache(); }';
        $this->scripts['app-c'] = 'touch("../c-ran");';

        $results = $this->orchestrator->run(
            [$this->createProject('app-a'), $this->createProject('app-b'), $this->createProject('app-c')],
            parallel: 2,
        );

        self::assertSame(['app-a', 'app-b', 'app-c'], array_map(static fn ($r) => $r->project->name, $results));
        self::assertFalse($this->orchestrator->hasFailed($results));
        self::assertLessThan($results[0]->duration, $results[1]->duration);
    }

    public function testGitStateIsCheckedAgainAfterTheScan(): void
    {
        // The project was clean when scanned, but has been modified since
        $project = $this->createProject('app');
        self::assertTrue($project->isGitClean);
        touch($project->path . '/edited-during-prompt.txt');

        $this->assertResult(UpdateStatus::SKIPPED, 'DIRTY_GIT', $this->orchestrator->run([$project])[0]);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function testProjectsSharingARepositoryAreAllUpdated(int $parallel): void
    {
        mkdir($this->tmpDir . '/mono');
        $projects = [
            $this->createProject('mono/api', git: false),
            $this->createProject('mono/web', git: false),
        ];
        $this->initRepository($this->tmpDir . '/mono');
        $this->scripts['api'] = 'file_put_contents("composer.lock", "changed");';

        $results = $this->orchestrator->run($projects, parallel: $parallel, autoBranchName: self::BRANCH);

        $this->assertResult(UpdateStatus::SUCCESS, null, $results[0]);
        $this->assertResult(UpdateStatus::SUCCESS, null, $results[1]);
        self::assertSame(self::BRANCH, $this->currentBranch($projects[0]));
    }

    public function testAutoBranchCreation(): void
    {
        $project = $this->createProject('app');
        $results = $this->orchestrator->run([$project], autoBranchName: self::BRANCH);

        $this->assertResult(UpdateStatus::SUCCESS, null, $results[0]);
        self::assertSame(self::BRANCH, $results[0]->branch);
        self::assertSame(self::BRANCH, $this->currentBranch($project));
    }

    public function testSkipsIfBranchExistsButIsNotCheckedOut(): void
    {
        $project = $this->createProject('app');
        $this->git($project->path, 'branch', self::BRANCH);

        $results = $this->orchestrator->run([$project], autoBranchName: self::BRANCH);

        $this->assertResult(UpdateStatus::SKIPPED, 'BRANCH_EXISTS', $results[0]);
        self::assertSame('main', $this->currentBranch($project));
        self::assertSame([], $this->updated);
    }

    public function testContinuesOnCheckedOutUpdateBranch(): void
    {
        $project = $this->createProject('app');
        $this->git($project->path, 'checkout', '-b', self::BRANCH);

        $results = $this->orchestrator->run([$project], autoBranchName: self::BRANCH);

        $this->assertResult(UpdateStatus::SUCCESS, null, $results[0]);
        self::assertSame(self::BRANCH, $results[0]->branch);
    }

    public function testBranchCreationErrorIsAFailure(): void
    {
        $results = $this->orchestrator->run([$this->createProject('app')], autoBranchName: 'bad name');

        $this->assertResult(UpdateStatus::FAILED, 'BRANCH_FAILED', $results[0]);
        self::assertStringContainsString('not a valid branch name', $results[0]->errorDetail());
        self::assertNull($results[0]->branch);
        self::assertSame([], $this->updated);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function testDryRunChangesNothing(int $parallel): void
    {
        $project = $this->createProject('app');

        $results = $this->orchestrator->run([$project], dryRun: true, parallel: $parallel, autoBranchName: self::BRANCH);

        $this->assertResult(UpdateStatus::SKIPPED, 'DRY_RUN', $results[0]);
        self::assertSame('main', $this->currentBranch($project));
        self::assertFalse((new GitBranchManager())->branchExists($project->path, self::BRANCH));
        self::assertSame([], $this->updated);
    }

    public function testDryRunReportsExistingBranch(): void
    {
        $project = $this->createProject('app');
        $this->git($project->path, 'branch', self::BRANCH);

        $results = $this->orchestrator->run([$project], dryRun: true, autoBranchName: self::BRANCH);

        $this->assertResult(UpdateStatus::SKIPPED, 'BRANCH_EXISTS', $results[0]);
    }

    // -------------------------------------------------------------------------

    private function assertResult(UpdateStatus $status, ?string $reason, UpdateResult $result): void
    {
        self::assertSame([$status, $reason], [$result->status, $result->reason], $result->errorDetail());
    }

    private function createProject(string $name, bool $git = true): Project
    {
        $path = $this->tmpDir . '/' . $name;
        mkdir($path);
        touch($path . '/composer.json');

        if ($git) {
            $this->initRepository($path);
        }

        return new Project(basename($name), $path, 'v11.0.0', '^8.2', $git, $git);
    }

    private function initRepository(string $path): void
    {
        $this->git($path, 'init');
        $this->git($path, 'checkout', '-B', 'main');
        $this->git($path, 'add', '.');
        $this->git($path, '-c', 'user.name=Orchard', '-c', 'user.email=test@orchard.dev', 'commit', '-m', 'Initial');
    }

    private function git(string $path, string ...$arguments): void
    {
        (new Process(['git', ...$arguments], $path))->mustRun();
    }

    private function currentBranch(Project $project): ?string
    {
        return (new GitBranchManager())->getCurrentBranch($project->path);
    }
}
