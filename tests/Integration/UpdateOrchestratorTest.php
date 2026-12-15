<?php

declare(strict_types=1);

namespace Orchard\Tests\Integration;

use Orchard\DTO\PackageChange;
use Orchard\DTO\Project;
use Orchard\DTO\UpdateResult;
use Orchard\DTO\UpdateStatus;
use Orchard\Service\ComposerRunner;
use Orchard\Service\GitBranchManager;
use Orchard\Service\GitGuard;
use Orchard\Service\LockFileComparer;
use Orchard\Service\NpmUpdater;
use Orchard\Service\UpdateListener;
use Orchard\Service\UpdateOrchestrator;
use Orchard\Tests\RemovesDirectories;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Runs against real git repositories and real processes. Only the composer
 * command is replaced, by a PHP script chosen per project.
 */
class UpdateOrchestratorTest extends TestCase
{
    use RemovesDirectories;

    private const BRANCH = 'chore/orchard-update-2026-02-19';

    private const CHANGE_LOCK = 'file_put_contents("composer.lock", json_encode(["packages" => [["name" => "acme/new", "version" => "1.0"]]]));';

    private const CHANGE_NPM_LOCK = 'file_put_contents("package-lock.json", json_encode(["packages" => ['
        . '"node_modules/vite" => ["version" => "5.4.0"], "node_modules/vite/node_modules/esbuild" => ["version" => "0.21.0"]]]));';

    /** @var array<string, string> PHP code to run instead of npm, by project name */
    private array $npmScripts = [];

    /** @var list<string> How npm was run, in order */
    private array $npmModes = [];

    private string $tmpDir;
    private UpdateOrchestrator $orchestrator;

    /** @var array<string, string> PHP code to run instead of composer, by project name */
    private array $scripts = [];

    /** @var list<string> Names of the projects composer was prepared for */
    private array $updated = [];

    /** @var array<string, list<string>> Packages composer was limited to, by project name */
    private array $packages = [];

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/orchard_update_' . uniqid();
        mkdir($this->tmpDir, 0755, true);

        $composer = $this->createStub(ComposerRunner::class);
        $composer->method('createUpdateProcess')->willReturnCallback(function (string $path, int $timeout, array $packages): Process {
            $name                  = basename($path);
            $this->packages[$name] = $packages;
            $this->updated[]       = $name;

            return new Process([PHP_BINARY, '-r', $this->scripts[$name] ?? ''], $path, timeout: $timeout ?: null);
        });

        $this->orchestrator = new UpdateOrchestrator(
            new GitGuard(),
            $composer,
            new GitBranchManager(),
            new LockFileComparer(),
        );
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    public function testLimitsEachProjectToItsOwnPackages(): void
    {
        $a = $this->createProject('app-a');
        $b = $this->createProject('app-b');

        $results = $this->orchestrator->run([$a, $b], packages: [$a->path => ['acme/one']]);

        self::assertSame(['app-a' => ['acme/one'], 'app-b' => []], $this->packages);
        self::assertSame(['acme/one'], $results[0]->packages);
    }

    public function testChecksRunInOrderInTheProject(): void
    {
        $project = $this->createProject('app');
        $this->scripts['app'] = self::CHANGE_LOCK;

        $result = $this->orchestrator->run([$project], checks: ['echo one>>checks.log', 'echo two>>checks.log'])[0];

        $this->assertResult(UpdateStatus::SUCCESS, null, $result);
        self::assertSame(['one', 'two'], array_map('trim', file($project->path . '/checks.log')));
    }

    public function testFailedCheckFailsTheProjectAndStopsLaterChecks(): void
    {
        $project = $this->createProject('app');
        $this->scripts['app'] = self::CHANGE_LOCK;

        $result = $this->orchestrator->run([$project], checks: ['echo Broken test&& exit 3', 'echo two>>checks.log'])[0];

        $this->assertResult(UpdateStatus::FAILED, 'Check failed: echo Broken test&& exit 3', $result);
        self::assertStringContainsString('Broken test', $result->errorDetail());
        self::assertCount(1, $result->changes);
        self::assertFileDoesNotExist($project->path . '/checks.log');
    }

    public function testChecksDoNotRunWithoutChangesOrAfterFailure(): void
    {
        $this->scripts['failing'] = self::CHANGE_LOCK . ' exit(1);';

        $results = $this->orchestrator->run(
            [$this->createProject('unchanged'), $this->createProject('failing')],
            checks: ['exit 9'],
        );

        $this->assertResult(UpdateStatus::SUCCESS, null, $results[0]);
        $this->assertResult(UpdateStatus::FAILED, 'Composer exited with code 1', $results[1]);
    }

    public function testCheckTimeout(): void
    {
        $this->scripts['app'] = self::CHANGE_LOCK;
        $check = sprintf('"%s" -r "sleep(20);"', PHP_BINARY);

        $result = $this->orchestrator->run([$this->createProject('app')], timeout: 2, checks: [$check])[0];

        $this->assertResult(UpdateStatus::FAILED, 'Check timed out after 2s: ' . $check, $result);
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
        $this->scripts['app-a'] = 'sleep(10);';

        $results = $this->orchestrator->run(
            [$this->createProject('app-a'), $this->createProject('app-b')],
            parallel: $parallel,
            timeout: 1,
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
        $this->scripts['app-a'] = 'while (!file_exists("../c-ran")) { usleep(10000); clearstatcache(); }';
        $this->scripts['app-c'] = 'touch("../c-ran");';

        $results = $this->orchestrator->run(
            [$this->createProject('app-a'), $this->createProject('app-b'), $this->createProject('app-c')],
            parallel: 2,
            timeout: 10,
        );

        self::assertSame(['app-a', 'app-b', 'app-c'], array_map(static fn ($r) => $r->project->name, $results));
        self::assertFalse($this->orchestrator->hasFailed($results));
        self::assertLessThan($results[0]->duration, $results[1]->duration);
    }

    #[TestWith([0, UpdateStatus::SUCCESS])]
    #[TestWith([1, UpdateStatus::FAILED])]
    public function testPackageChangesAreReportedEvenOnFailure(int $exitCode, UpdateStatus $status): void
    {
        // Composer can fail after writing the lock file, for example in a script
        $lock = '{"packages": [{"name": "acme/a", "version": "v2"}]}';
        $this->scripts['app'] = sprintf('file_put_contents("composer.lock", %s); exit(%d);', var_export($lock, true), $exitCode);

        $result = $this->orchestrator->run([$this->createProject('app')])[0];

        self::assertSame($status, $result->status);
        self::assertEquals([new PackageChange('acme/a', null, 'v2', false)], $result->changes);
    }

    public function testListenerFollowsTheRun(): void
    {
        $listener = new class implements UpdateListener {
            public array $finished = [];
            public array $activities = [];

            public function progress(array $running, int $finished, int $total): void
            {
                foreach ($running as $update) {
                    $this->activities[] = [$update->project->name, $update->activity, $total];
                }
            }

            public function finished(UpdateResult $result): void
            {
                $this->finished[] = $result->project->name;
            }
        };
        $this->scripts['slow'] = 'fwrite(STDERR, "Loading\nUpdating dependencies\n"); usleep(900000);';

        $results = $this->orchestrator->run(
            [$this->createProject('slow'), $this->createProject('fast')],
            parallel: 2,
            listener: $listener,
        );

        self::assertSame(['fast', 'slow'], $listener->finished);
        self::assertSame(['slow', 'fast'], array_map(static fn ($r) => $r->project->name, $results));
        self::assertContains(['slow', 'Updating dependencies', 2], $listener->activities);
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

    public function testNpmRunsAfterComposerAndBothChangesAreReported(): void
    {
        $project = $this->createNpmProject('app');
        $this->scripts['app'] = self::CHANGE_LOCK . ' file_put_contents("steps.log", "composer\n", FILE_APPEND);';
        $this->npmScripts['app'] = self::CHANGE_NPM_LOCK . ' file_put_contents("steps.log", "npm\n", FILE_APPEND);';

        $result = $this->npmOrchestrator()->run([$project], checks: ['echo check>>steps.log'], npm: NpmUpdater::UPDATE)[0];

        $this->assertResult(UpdateStatus::SUCCESS, null, $result);
        self::assertSame(['composer', 'npm', 'check'], array_map('trim', file($project->path . '/steps.log')));
        self::assertEquals([
            new PackageChange('acme/new', null, '1.0', false),
            new PackageChange('vite', '5.0.0', '5.4.0', true, PackageChange::NPM),
            new PackageChange('vite/node_modules/esbuild', '0.19.0', '0.21.0', false, PackageChange::NPM),
        ], $result->changes);
        self::assertSame([NpmUpdater::UPDATE], $this->npmModes);
    }

    public function testNpmDoesNotRunAfterComposerFailsOrWithoutItsLockFile(): void
    {
        $failing = $this->createNpmProject('failing');
        $yarn    = $this->createProject('yarn', files: ['package.json' => '{}', 'yarn.lock' => '']);
        $this->scripts['failing'] = 'exit(1);';

        $results = $this->npmOrchestrator()->run([$failing, $yarn], npm: NpmUpdater::UPDATE);

        $this->assertResult(UpdateStatus::FAILED, 'Composer exited with code 1', $results[0]);
        $this->assertResult(UpdateStatus::SUCCESS, null, $results[1]);
        self::assertSame([], $this->npmModes);
    }

    public function testOnlyNpmRunsWhereOnlyItHasSomethingToFix(): void
    {
        $project = $this->createNpmProject('app');
        $this->npmScripts['app'] = self::CHANGE_NPM_LOCK;

        $result = $this->npmOrchestrator()->run([$project], npm: NpmUpdater::FIX, npmOnly: [$project->path])[0];

        $this->assertResult(UpdateStatus::SUCCESS, null, $result);
        self::assertSame([], $this->updated);
        self::assertSame([NpmUpdater::FIX], $this->npmModes);
        self::assertCount(2, $result->changes);
    }

    // What "npm audit fix" prints when some fixes need breaking changes
    #[TestWith(['35 vulnerabilities (7 low, 18 moderate, 8 high, 2 critical)', '35 vulnerabilities'])]
    #[TestWith(['1 high severity vulnerability', '1 vulnerability'])]
    public function testVulnerabilitiesThatNpmCannotFixAreAWarning(string $summary, string $count): void
    {
        $project = $this->createNpmProject('app');
        $this->npmScripts['app'] = self::CHANGE_NPM_LOCK . sprintf(' echo "\n%s\n\nTo address all issues, run:\n  npm audit fix --force\n"; exit(1);', $summary);

        $result = $this->npmOrchestrator()->run([$project], npm: NpmUpdater::FIX)[0];

        $this->assertResult(UpdateStatus::SUCCESS, null, $result);
        self::assertSame(
            "npm could not fix $count without breaking changes. Run \"npm audit\" in the project to see them.",
            $result->warning,
        );
    }

    public function testNpmErrorKeepsComposersUpdateButNoneOfNpmsChanges(): void
    {
        $project = $this->createNpmProject('app');
        $lock    = (string) file_get_contents($project->path . '/package-lock.json');
        $this->scripts['app']    = self::CHANGE_LOCK;
        $this->npmScripts['app'] = self::CHANGE_NPM_LOCK
            . ' echo "1 vulnerability\n"; fwrite(STDERR, "npm error Cannot read properties of null\nnpm error A complete log\n"); exit(1);';

        $result = $this->npmOrchestrator()->run([$project], checks: ['echo ran>check.log'], npm: NpmUpdater::FIX)[0];

        $this->assertResult(UpdateStatus::SUCCESS, null, $result);
        self::assertSame(
            'npm failed, so JavaScript packages were not updated: npm exited with code 1 (Cannot read properties of null)',
            $result->warning,
        );
        self::assertSame($lock, file_get_contents($project->path . '/package-lock.json'));
        self::assertSame([PackageChange::COMPOSER], array_unique(array_column($result->changes, 'manager')));
        self::assertFileExists($project->path . '/check.log');
    }

    public function testNpmErrorFailsTheProjectWhenOnlyNpmRuns(): void
    {
        $project = $this->createNpmProject('app');
        $this->npmScripts['app'] = 'fwrite(STDERR, "npm error code ERESOLVE\n"); exit(1);';

        $result = $this->npmOrchestrator()->run([$project], npm: NpmUpdater::FIX, npmOnly: [$project->path])[0];

        $this->assertResult(UpdateStatus::FAILED, 'npm exited with code 1', $result);
        self::assertStringContainsString('ERESOLVE', $result->errorOutput);
    }

    private function npmOrchestrator(): UpdateOrchestrator
    {
        $npm = $this->createPartialMock(NpmUpdater::class, ['createProcess']);
        $npm->method('createProcess')->willReturnCallback(function (string $path, string $mode, int $timeout): Process {
            $this->npmModes[] = $mode;

            return new Process([PHP_BINARY, '-r', $this->npmScripts[basename($path)] ?? ''], $path, timeout: $timeout ?: null);
        });

        $composer = (new \ReflectionProperty($this->orchestrator, 'composerRunner'))->getValue($this->orchestrator);

        return new UpdateOrchestrator(new GitGuard(), $composer, new GitBranchManager(), new LockFileComparer(), npmUpdater: $npm);
    }

    /**
     * A project whose package-lock.json locks vite 5.0.0 and the esbuild inside it.
     */
    private function createNpmProject(string $name): Project
    {
        return $this->createProject($name, files: [
            'package.json'      => '{"devDependencies": {"vite": "^5.0"}}',
            'package-lock.json' => (string) json_encode(['packages' => [
                ''                                       => ['name' => $name],
                'node_modules/vite'                      => ['version' => '5.0.0'],
                'node_modules/vite/node_modules/esbuild' => ['version' => '0.19.0'],
            ]]),
        ]);
    }

    private function assertResult(UpdateStatus $status, ?string $reason, UpdateResult $result): void
    {
        self::assertSame([$status, $reason], [$result->status, $result->reason], $result->errorDetail());
    }

    /**
     * @param array<string, string> $files Other files to commit, by name
     */
    private function createProject(string $name, bool $git = true, array $files = []): Project
    {
        $path = $this->tmpDir . '/' . $name;
        mkdir($path);
        touch($path . '/composer.json');

        foreach ($files as $file => $content) {
            file_put_contents($path . '/' . $file, $content);
        }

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
