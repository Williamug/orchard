<?php

declare(strict_types=1);

namespace Orchard\Tests\Integration;

use Orchard\Application;
use Orchard\Service\ConfigLoader;
use Orchard\Tests\FakesComposer;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Process\Process;

#[RequiresOperatingSystem('Linux|Darwin')]
class TargetedUpdateTest extends TestCase
{
    use FakesComposer;

    /** Reports acme/bad as vulnerable until the project has a file named "fixed" */
    private const COMPOSER = <<<'SH'
        if [ "$1" = audit ]; then
            [ -f unreachable ] && { echo "No network" >&2; exit 100; }
            if grep -q acme/bad composer.lock && [ ! -f fixed ]; then
                echo '{"advisories": {"acme/bad": [{"title": "Flaw"}]}, "abandoned": {}}'; exit 1
            fi
            echo '{"advisories": [], "abandoned": {}}'; exit 0
        fi
        echo "$(basename "$PWD"): $* minimal=$COMPOSER_MINIMAL_CHANGES" >> ../../calls
        SH;

    #[TestWith(['acme/bad', 'acme/bad'])]
    #[TestWith(['ACME/Bad', 'acme/bad'])]
    #[TestWith(['acme/*', 'acme/bad acme/good'])]
    public function testPackageIsUpdatedWhereInstalled(string $pattern, string $expected): void
    {
        $this->createProject('with', ['acme/bad', 'acme/good', 'other/lib']);
        $this->createProject('without', ['other/lib']);
        $this->fakeComposer(self::COMPOSER);

        [$exitCode, $projects] = $this->update(['--package' => [$pattern]]);

        self::assertSame(0, $exitCode);
        self::assertSame(['success', 'skipped'], array_column($projects, 'status'));
        self::assertSame('NOT_INSTALLED', $projects[1]['reason']);
        self::assertStringEndsWith("--no-progress $expected minimal=1\n", $this->calls());
        self::assertStringNotContainsString('without:', $this->calls());
    }

    /** As the menu bar app asks before it updates one project */
    public function testDryRunOfOneProjectSaysWhatWouldRun(): void
    {
        $this->createProject('with', ['acme/bad', 'acme/good']);
        $this->createProject('other', ['acme/bad']);
        $this->fakeComposer(self::COMPOSER);

        [$exitCode, $projects, , $checks] = $this->update([
            '--path'    => $this->tmpDir . '/fleet/with',
            '--security' => true,
            '--dry-run'  => true,
            '--check'    => ['php artisan test'],
        ]);

        self::assertSame(0, $exitCode);
        self::assertSame(['with'], array_column($projects, 'name'));
        self::assertSame(['acme/bad'], $projects[0]['packages']);
        self::assertSame(['php artisan test'], $checks);
    }

    public function testFullUpdateIsNotLimited(): void
    {
        $this->createProject('app', ['acme/bad']);
        $this->fakeComposer(self::COMPOSER);

        [, $projects] = $this->update([]);

        self::assertSame([], $projects[0]['packages']);
        self::assertStringEndsWith("--no-progress minimal=\n", $this->calls());
    }

    public function testSecurityUpdatesOnlyVulnerablePackages(): void
    {
        $this->createProject('bad', ['acme/bad', 'acme/good']);
        $this->createProject('fine', ['acme/good']);
        $this->createProject('offline', ['acme/good'], ['unreachable']);
        $this->fakeComposer(self::COMPOSER . "\ntouch fixed");

        [$exitCode, $projects] = $this->update(['--security' => true]);

        self::assertSame(1, $exitCode);
        self::assertSame(['bad', 'fine', 'offline'], array_column($projects, 'name'));
        self::assertSame([null, 'NOT_VULNERABLE', 'AUDIT_FAILED'], array_column($projects, 'reason'));
        self::assertSame(['acme/bad'], $projects[0]['packages']);
        self::assertNull($projects[0]['warning']);
        self::assertSame('No network', $projects[2]['error']);
        self::assertSame(1, substr_count($this->calls(), "\n"));
    }

    public function testSecurityReportsWhatCouldNotBeFixed(): void
    {
        $this->createProject('stuck', ['acme/bad']);
        $this->fakeComposer(self::COMPOSER);

        [$exitCode, $projects] = $this->update(['--security' => true]);

        self::assertSame(1, $exitCode);
        self::assertSame('success', $projects[0]['status']);
        self::assertSame('Still vulnerable: acme/bad', $projects[0]['warning']);
    }

    public function testDryRunShowsTheTargetsWithoutUpdating(): void
    {
        $this->createProject('app', ['acme/bad']);
        $this->fakeComposer(self::COMPOSER);

        [$exitCode, $projects] = $this->update(['--security' => true, '--dry-run' => true]);

        self::assertSame(0, $exitCode);
        self::assertSame('DRY_RUN', $projects[0]['reason']);
        self::assertSame(['acme/bad'], $projects[0]['packages']);
        self::assertFileDoesNotExist($this->tmpDir . '/calls');
    }

    #[TestWith([['--package' => ['--no-scripts']], '--package must be a name'])]
    #[TestWith([['--package' => ['acme/bad:^2']], '--package must be a name'])]
    #[TestWith([['--package' => ['a/b'], '--security' => true], '--package cannot be combined'])]
    #[TestWith([['--check' => ['true'], '--no-checks' => true], '--check cannot be combined'])]
    #[TestWith([['--check' => [' ']], '--check must be a command'])]
    public function testRejectsInvalidOptions(array $options, string $message): void
    {
        $this->createProject('app', []);

        [$exitCode, , $error] = $this->update($options);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString($message, $error);
    }

    /**
     * @return array{int, list<array<string, mixed>>, string, list<string>|null}
     */
    private function update(array $options): array
    {
        $application = new Application(new ConfigLoader(null));
        $application->setAutoExit(false);

        $tester   = new ApplicationTester($application);
        $exitCode = $tester->run(['command' => 'update', '--path' => $this->tmpDir . '/fleet', '--json' => true, ...$options]);
        $result   = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);

        return [$exitCode, $result['projects'] ?? [], $result['error'] ?? '', $result['checks'] ?? null];
    }

    private function calls(): string
    {
        return (string) file_get_contents($this->tmpDir . '/calls');
    }

    private function createProject(string $name, array $packages, array $files = []): void
    {
        $path = $this->tmpDir . '/fleet/' . $name;
        mkdir($path, 0755, true);
        file_put_contents($path . '/composer.json', '{"require": {"laravel/framework": "^12.0"}}');
        file_put_contents($path . '/composer.lock', json_encode([
            'packages' => array_map(static fn (string $package) => ['name' => $package, 'version' => '1.0'], $packages),
        ], JSON_UNESCAPED_SLASHES));
        array_map(static fn (string $file) => touch($path . '/' . $file), $files);

        foreach ([
            ['init'],
            ['add', '.'],
            ['-c', 'user.name=Orchard', '-c', 'user.email=test@orchard.dev', 'commit', '-m', 'Initial'],
        ] as $arguments) {
            (new Process(['git', ...$arguments], $path))->mustRun();
        }
    }
}
