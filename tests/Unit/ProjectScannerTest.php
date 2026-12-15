<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\DTO\SupportState;
use Orchard\Service\GitGuard;
use Orchard\Service\LaravelDetector;
use Orchard\Service\ProjectScanner;
use Orchard\Service\SupportPolicy;
use Orchard\Tests\RemovesDirectories;
use PHPUnit\Framework\TestCase;

class ProjectScannerTest extends TestCase
{
    use RemovesDirectories;

    private string $tmpDir;
    private ProjectScanner $scanner;

    protected function setUp(): void
    {
        $this->tmpDir  = sys_get_temp_dir() . '/orchard_scan_' . uniqid();
        mkdir($this->tmpDir, 0755, true);

        // Use real LaravelDetector; mock GitGuard to always return clean/not-repo
        $gitGuard = $this->createMock(GitGuard::class);
        $gitGuard->method('isRepo')->willReturn(false);
        $gitGuard->method('isClean')->willReturn(false);

        $this->scanner = new ProjectScanner(new LaravelDetector(), $gitGuard);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    public function testScanDetectsLaravelProjects(): void
    {
        $this->createLaravelProject('my-app');
        $this->createNonLaravelProject('some-lib');

        $projects = $this->scanner->scan($this->tmpDir);

        self::assertCount(1, $projects);
        self::assertSame('my-app', $projects[0]->name);
    }

    public function testScanIgnoresNonLaravelProjects(): void
    {
        $this->createNonLaravelProject('plain-php');

        $projects = $this->scanner->scan($this->tmpDir);

        self::assertCount(0, $projects);
    }

    public function testScanReturnsEmptyArrayForEmptyDirectory(): void
    {
        $projects = $this->scanner->scan($this->tmpDir);
        self::assertSame([], $projects);
    }

    public function testScanRespectsExcludeList(): void
    {
        $this->createLaravelProject('app-a');
        $this->createLaravelProject('app-b');

        $projects = $this->scanner->scan($this->tmpDir, false, ['app-a']);

        self::assertCount(1, $projects);
        self::assertSame('app-b', $projects[0]->name);
    }

    public function testScanDetectsMultipleProjects(): void
    {
        $this->createLaravelProject('alpha');
        $this->createLaravelProject('beta');
        $this->createLaravelProject('gamma');

        $projects = $this->scanner->scan($this->tmpDir);

        self::assertCount(3, $projects);
    }

    public function testRecursiveScanIgnoresInstalledDependencies(): void
    {
        $this->createLaravelProject('my-app');
        $this->createLaravelProject('my-app/vendor/livewire/livewire');
        $this->createLaravelProject('my-app/node_modules/some-package');

        $projects = $this->scanner->scan($this->tmpDir, true);

        self::assertSame(['my-app'], array_column($projects, 'name'));
    }

    public function testScanIncludesBaseDirectoryItself(): void
    {
        $this->createLaravelProject('my-app');
        $this->createLaravelProject('my-app/admin');

        $names = array_column($this->scanner->scan($this->tmpDir . '/my-app'), 'name');

        self::assertSame(['admin', 'my-app'], $names);
    }

    public function testRelativeBaseDirectoryGetsItsRealName(): void
    {
        $this->createLaravelProject('my-app');
        $previous = getcwd();
        chdir($this->tmpDir . '/my-app');

        try {
            $projects = $this->scanner->scan('.');
        } finally {
            chdir($previous);
        }

        self::assertSame(['my-app'], array_column($projects, 'name'));
    }

    public function testSymlinkedBaseDirectoryKeepsItsName(): void
    {
        $this->createLaravelProject('release-42');
        symlink($this->tmpDir . '/release-42', $this->tmpDir . '/current');

        $projects = $this->scanner->scan($this->tmpDir . '/current');

        self::assertSame(['current'], array_column($projects, 'name'));
    }

    public function testRecursiveScanFindsNestedProjects(): void
    {
        $this->createLaravelProject('clients/acme/api');
        $this->createLaravelProject('clients/acme/api/apps/admin');

        $names = array_column($this->scanner->scan($this->tmpDir, true), 'name');
        sort($names);

        self::assertSame(['admin', 'api'], $names);
    }

    public function testProjectsInTestsOfAnotherProjectAreIgnored(): void
    {
        $this->createLaravelProject('package-app');
        $this->createLaravelProject('package-app/tests/Fixtures/sample-project');
        $this->createLaravelProject('other-app/Tests/app');
        $this->createLaravelProject('tests/real-app');

        $names = array_column($this->scanner->scan($this->tmpDir, true), 'name');
        sort($names);

        self::assertSame(['app', 'package-app', 'real-app'], $names);
    }

    public function testBaseDirectoryTestsAreIgnored(): void
    {
        $this->createLaravelProject('my-app');
        $this->createLaravelProject('my-app/tests/example');

        $names = array_column($this->scanner->scan($this->tmpDir . '/my-app'), 'name');

        self::assertSame(['my-app'], $names);
    }

    // -------------------------------------------------------------------------

    public function testScanReadsSupportStatus(): void
    {
        $this->createLaravelProject('app');
        file_put_contents($this->tmpDir . '/app/composer.json', json_encode([
            'require' => ['php' => '^8.1', 'laravel/framework' => '^10.0'],
            'config'  => ['platform' => ['php' => '8.3.0']],
        ]));
        file_put_contents($this->tmpDir . '/app/composer.lock', json_encode([
            'packages' => [['name' => 'laravel/framework', 'version' => 'v10.48.0']],
        ]));

        $project = $this->scanner->scan($this->tmpDir)[0];

        self::assertSame('10', $project->laravelSupport?->version);
        self::assertSame(SupportState::ENDED, $project->laravelSupport->state);
        self::assertSame('8.3', $project->phpSupport?->version);
        self::assertSame(SupportPolicy::PLATFORM, $project->phpSupport->basis);
    }

    private function createLaravelProject(string $name): void
    {
        $dir = $this->tmpDir . '/' . $name;
        mkdir($dir, 0755, true);

        file_put_contents($dir . '/composer.json', json_encode([
            'require' => ['laravel/framework' => '^11.0'],
        ]));
    }

    private function createNonLaravelProject(string $name): void
    {
        $dir = $this->tmpDir . '/' . $name;
        mkdir($dir, 0755, true);

        file_put_contents($dir . '/composer.json', json_encode([
            'require' => ['symfony/console' => '^7.0'],
        ]));
    }
}
