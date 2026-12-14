<?php

declare(strict_types=1);

namespace Orchard\Tests\Integration;

use Orchard\Application;
use Orchard\Service\ConfigLoader;
use Orchard\Tests\FakesComposer;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Process\Process;

#[RequiresOperatingSystem('Linux|Darwin')]
class InteractiveUpdateTest extends TestCase
{
    use FakesComposer;

    public function testPreviewShowsWhatWillHappenBeforeUpdating(): void
    {
        $this->createProject('clean');
        $this->createProject('dirty');
        touch($this->tmpDir . '/fleet/dirty/new-file');
        $this->fakeComposer('touch ../updated');

        [$exitCode, $display] = $this->update(['clean, dirty', 'no'], ['--auto-branch' => true, '--branch-prefix' => 'up']);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('clean will be updated', $display);
        self::assertStringContainsString('dirty will be skipped (DIRTY_GIT)', $display);
        self::assertStringContainsString('on branch up-', $display);
        self::assertStringContainsString('Update 1 project(s)? [Y/n]', $display);
        self::assertStringContainsString('Nothing was updated', $display);
        self::assertFileDoesNotExist($this->tmpDir . '/fleet/updated');
    }

    public function testConfirmedUpdateRuns(): void
    {
        $this->createProject('app');
        $this->fakeComposer('touch ../updated');

        [$exitCode, $display] = $this->update(['app', 'yes']);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('app — success', $display);
        self::assertFileExists($this->tmpDir . '/fleet/updated');
    }

    public function testSkippedProjectsAreCountedButNotRepeated(): void
    {
        $this->createProject('clean');
        $this->createProject('dirty');
        touch($this->tmpDir . '/fleet/dirty/new-file');
        $this->fakeComposer('exit 0');

        [, $display] = $this->update(['clean, dirty', 'yes']);

        self::assertStringContainsString('updating 1 project(s)', $display);
        self::assertStringNotContainsString('dirty — skipped', $display);
        self::assertStringContainsString('1 updated', $display);
        self::assertStringContainsString('1 skipped', $display);
    }

    public function testEnterAcceptsTheDefault(): void
    {
        $this->createProject('app');
        $this->fakeComposer('exit 1');

        [$exitCode, $display] = $this->update(['app', '', '']);

        // Yes to updating, no to retrying
        self::assertSame(1, $exitCode);
        self::assertSame(1, substr_count($display, 'app — failed'));
    }

    public function testEndOfInputDoesNotConfirm(): void
    {
        $this->createProject('app');
        $this->fakeComposer('touch ../updated');

        [$exitCode] = $this->update(['app']);

        self::assertSame(0, $exitCode);
        self::assertFileDoesNotExist($this->tmpDir . '/fleet/updated');
    }

    public function testNothingToUpdateDoesNotAsk(): void
    {
        $this->createProject('app');
        touch($this->tmpDir . '/fleet/app/new-file');

        [$exitCode, $display] = $this->update(['app']);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('Nothing to update.', $display);
        self::assertStringNotContainsString('[Y/n]', $display);
    }

    public function testRetryReplacesTheFailedResult(): void
    {
        $this->createProject('flaky');
        $this->createProject('stable');
        $this->fakeComposer('case "$PWD" in *flaky) [ -f ../tried ] || { touch ../tried; echo "Network error" >&2; exit 1; };; esac');

        [$exitCode, $display] = $this->update(['flaky, stable', 'yes', 'yes']);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('Network error', $display);
        self::assertStringContainsString('Retry 1 failed project(s)? [y/N]', $display);
        self::assertStringContainsString('flaky — success', $display);
        self::assertStringContainsString('2 updated', $display);
        self::assertStringContainsString('0 failed', $display);
        self::assertSame(1, substr_count($display, 'stable — success'));
    }

    public function testDecliningTheRetryKeepsTheFailure(): void
    {
        $this->createProject('app');
        $this->fakeComposer('exit 1');

        [$exitCode, $display] = $this->update(['app', 'yes', 'yes', 'no']);

        self::assertSame(1, $exitCode);
        self::assertSame(2, substr_count($display, 'app — failed'));
        self::assertStringContainsString('1 failed', $display);
    }

    public function testFailureThatLeftChangesIsNotRetried(): void
    {
        $this->createProject('app');
        $this->fakeComposer('touch half-done; exit 1');

        [$exitCode, $display] = $this->update(['app', 'yes']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('1 failed project(s) cannot be retried', $display);
        self::assertStringNotContainsString('[y/N]', $display);
    }

    /**
     * @return array{int, string}
     */
    private function update(array $answers, array $options = []): array
    {
        $application = new Application(new ConfigLoader(null));
        $application->setAutoExit(false);

        $tester = new ApplicationTester($application);
        $tester->setInputs($answers);
        $exitCode = $tester->run(
            ['command' => 'update', '--path' => $this->tmpDir . '/fleet', '--interactive' => true, ...$options],
            ['interactive' => true],
        );

        return [$exitCode, $tester->getDisplay()];
    }

    private function createProject(string $name): void
    {
        $path = $this->tmpDir . '/fleet/' . $name;
        mkdir($path, 0755, true);
        file_put_contents($path . '/composer.json', '{"require": {"laravel/framework": "^12.0"}}');

        foreach ([
            ['init'],
            ['add', '.'],
            ['-c', 'user.name=Orchard', '-c', 'user.email=test@orchard.dev', 'commit', '-m', 'Initial'],
        ] as $arguments) {
            (new Process(['git', ...$arguments], $path))->mustRun();
        }
    }
}
