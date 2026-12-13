<?php

declare(strict_types=1);

namespace Orchard\Tests\Integration;

use Orchard\Application;
use Orchard\Service\ConfigLoader;
use Orchard\Tests\RemovesDirectories;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Process\Process;

/**
 * Runs complete commands. Composer is never asked to update anything: the
 * update tests stop before that, with a dry run or a branch error.
 */
class ApplicationTest extends TestCase
{
    use RemovesDirectories;

    private string $tmpDir;
    private string $home;
    private string $fleet;
    private ApplicationTester $tester;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/orchard_app_' . uniqid();
        $this->home   = $this->tmpDir . '/home';
        $this->fleet  = $this->home . '/fleet';
        mkdir($this->home . '/empty', 0755, true);

        foreach (['app-a', 'app-b'] as $name) {
            mkdir($this->fleet . '/' . $name, 0755, true);
            file_put_contents($this->fleet . "/$name/composer.json", '{"require": {"laravel/framework": "^11.0"}}');
            $this->git($name, 'init');
            $this->git($name, 'add', '.');
            $this->git($name, '-c', 'user.name=Orchard', '-c', 'user.email=test@orchard.dev', 'commit', '-m', 'Initial');
        }

        $application = new Application(new ConfigLoader($this->home));
        $application->setAutoExit(false);
        $this->tester = new ApplicationTester($application);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    public function testUsesBasePathFromConfig(): void
    {
        $this->config(['base_path' => '~/fleet']);

        self::assertSame(['app-a', 'app-b'], $this->names($this->runJson('scan')));
    }

    #[TestWith(['scan'])]
    #[TestWith(['status'])]
    public function testReadOnlyCommandsRespectExclude(string $command): void
    {
        $this->config(['exclude' => ['app-a']]);

        self::assertSame(['app-b'], $this->names($this->runJson($command, ['--path' => $this->fleet])));
        self::assertSame(['app-a'], $this->names($this->runJson($command, ['--path' => $this->fleet, '--exclude' => 'app-b, '])));
    }

    #[DataProvider('projectCommands')]
    public function testMissingBasePathIsAnError(string $command): void
    {
        $this->config(['base_path' => '~/typo']);

        $result = $this->runJson($command, expectedExitCode: 2);

        self::assertStringContainsString('"base_path" does not exist', $result['error']);
        self::assertStringContainsString($this->home . '/typo', $result['error']);
    }

    public function testRelativeBasePathIsAnError(): void
    {
        $this->config(['base_path' => 'fleet']);

        self::assertStringContainsString('must be absolute', $this->runJson('scan', expectedExitCode: 2)['error']);
    }

    public function testPathOptionWorksWithBrokenBasePath(): void
    {
        $this->config(['base_path' => '~/typo']);

        self::assertCount(2, $this->runJson('scan', ['--path' => $this->fleet]));
    }

    #[DataProvider('projectCommands')]
    public function testInvalidPathOptionIsAnError(string $command): void
    {
        $result = $this->runJson($command, ['--path' => $this->home . '/nope'], expectedExitCode: 2);

        self::assertStringContainsString('Path does not exist', $result['error']);
    }

    #[DataProvider('projectCommands')]
    public function testJsonIsValidWithoutProjects(string $command): void
    {
        $result = $this->runJson($command, ['--path' => $this->home . '/empty']);

        self::assertSame([], $command === 'update' ? $result['projects'] : $result);
    }

    #[DataProvider('projectCommands')]
    public function testHumanOutputWithoutProjects(string $command): void
    {
        self::assertSame(0, $this->tester->run(['command' => $command, '--path' => $this->home . '/empty']));
        self::assertStringContainsString('No Laravel projects found.', $this->tester->getDisplay());
    }

    public static function projectCommands(): array
    {
        return [['scan'], ['status'], ['outdated'], ['audit'], ['update']];
    }

    public function testBrokenConfigStopsCommandsButNotHelpOrVersion(): void
    {
        file_put_contents($this->home . '/.orchard.json', '{bad');

        self::assertSame(2, $this->tester->run(['command' => 'update', '--path' => $this->fleet]));
        self::assertStringContainsString('is not valid JSON', $this->tester->getDisplay());

        self::assertSame(0, $this->tester->run(['--version' => true]));
        self::assertSame(0, $this->tester->run(['command' => 'update', '--help' => true]));
        // Refuses because the tests are not a PHAR, not because of the config
        $this->tester->run(['command' => 'self-update']);
        self::assertStringContainsString('not running as a PHAR', $this->tester->getDisplay());
    }

    public function testAuditFailsWhenProjectsCannotBeChecked(): void
    {
        // The projects have no lock file
        $result = $this->runJson('audit', ['--path' => $this->fleet], expectedExitCode: 1);

        self::assertSame([true, true], array_column($result, 'failed'));
        self::assertSame([], $result[0]['vulnerabilities']);
    }

    public function testUpdateDryRun(): void
    {
        $result = $this->runJson('update', ['--path' => $this->fleet, '--dry-run' => true]);

        self::assertSame(['DRY_RUN', 'DRY_RUN'], array_column($result['projects'], 'reason'));
    }

    public function testFailedUpdateExitsWithOne(): void
    {
        $result = $this->runJson(
            'update',
            ['--path' => $this->fleet, '--auto-branch' => true, '--branch-prefix' => 'bad name'],
            expectedExitCode: 1,
        );

        self::assertSame(2, $result['summary']['failed']);
    }

    #[TestWith(['app-b'])]
    #[TestWith(['1'])]
    #[TestWith(['nope', 'app-b'])]
    public function testInteractiveSelection(string ...$answers): void
    {
        $this->tester->setInputs($answers);
        $this->tester->run(
            ['command' => 'update', '--path' => $this->fleet, '--interactive' => true, '--dry-run' => true],
            ['interactive' => true],
        );

        $display = $this->tester->getDisplay();
        self::assertStringContainsString('updating 1 project(s)', $display);
        self::assertStringContainsString('app-b — skipped (DRY_RUN)', $display);
    }

    public function testInteractiveWithEmptyAnswerSelectsNothing(): void
    {
        $this->tester->setInputs(['']);
        $exitCode = $this->tester->run(
            ['command' => 'update', '--path' => $this->fleet, '--interactive' => true],
            ['interactive' => true],
        );

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('No projects selected', $this->tester->getDisplay());
    }

    #[TestWith(['--json'])]
    #[TestWith(['--no-interaction'])]
    public function testInteractiveRejectsConflictingOptions(string $option): void
    {
        $exitCode = $this->tester->run(
            ['command' => 'update', '--path' => $this->fleet, '--interactive' => true, $option => true],
        );

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('--interactive cannot be combined', $this->tester->getDisplay());
    }

    #[TestWith(['0'])]
    #[TestWith(['many'])]
    #[TestWith(['3x'])]
    public function testInvalidParallelOptionIsAnError(string $value): void
    {
        $result = $this->runJson('update', ['--path' => $this->fleet, '--parallel' => $value], expectedExitCode: 2);

        self::assertStringContainsString('--parallel', $result['error']);
    }

    // -------------------------------------------------------------------------

    private function config(array $settings): void
    {
        file_put_contents($this->home . '/.orchard.json', json_encode($settings));
    }

    private function runJson(string $command, array $options = [], int $expectedExitCode = 0): array
    {
        $exitCode = $this->tester->run(['command' => $command, '--json' => true, ...$options]);

        self::assertSame($expectedExitCode, $exitCode, $this->tester->getDisplay());

        return json_decode($this->tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function names(array $projects): array
    {
        $names = array_column($projects, 'name');
        sort($names);

        return $names;
    }

    private function git(string $project, string ...$arguments): void
    {
        (new Process(['git', ...$arguments], $this->fleet . '/' . $project))->mustRun();
    }
}
