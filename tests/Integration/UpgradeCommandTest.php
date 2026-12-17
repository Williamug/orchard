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

/**
 * "orchard upgrade" in real repositories. Only composer and gh are replaced.
 */
#[RequiresOperatingSystem('Linux|Darwin')]
class UpgradeCommandTest extends TestCase
{
    use FakesComposer;

    // "composer show" knows the versions of acme/ui, and "composer require" writes the new constraint and lock file
    private const COMPOSER = <<<'SH'
        dir=$(dirname "$0")
        echo "$*" >> "$dir/calls"
        case "$1" in
            show) echo '{"versions": ["dev-main", "2.1.0", "2.0.0", "1.9.0"]}' ;;
            require)
                [ -f "$dir/require-fails" ] && { echo 'Your requirements could not be resolved to an installable set of packages.' >&2; exit 2; }
                php -r '
                    [$package, $constraint] = explode(":", $argv[1]);
                    $json = json_decode(file_get_contents("composer.json"), true);
                    $json[isset($json["require-dev"][$package]) ? "require-dev" : "require"][$package] = $constraint;
                    file_put_contents("composer.json", json_encode($json));
                    file_put_contents("composer.lock", json_encode(["packages" => [["name" => $package, "version" => "2.1.0"]]]));
                ' "$2" ;;
        esac
        SH;

    private const GH = <<<'SH'
        #!/bin/sh
        dir=$(dirname "$0")
        case "$1 $2" in
            "auth token") true ;;
            "pr list") echo '[]' ;;
            "pr create") { echo "$*"; cat; } >> "$dir/created"; echo 'https://example.com/pull/5' ;;
        esac
        SH;

    private string $branch;

    protected function setUp(): void
    {
        $this->tmpDir       = sys_get_temp_dir() . '/orchard_upgrade_' . uniqid();
        $this->originalPath = (string) getenv('PATH');
        mkdir($this->tmpDir);
        putenv('PATH=' . $this->tmpDir . PATH_SEPARATOR . $this->originalPath);

        file_put_contents($this->tmpDir . '/gh', self::GH);
        chmod($this->tmpDir . '/gh', 0755);
        $this->fakeComposer(self::COMPOSER);
        $this->branch = 'chore/orchard-update-' . date('Y-m-d') . '-acme-ui-2.0';

        $this->createRepository('old', ['require' => ['acme/ui' => '^1.0']], '1.9.0');
        $this->createRepository('dev', ['require-dev' => ['acme/ui' => '^1.0']], '1.9.0', dev: true);
        $this->createRepository('current', ['require' => ['acme/ui' => '^2.0']], '2.1.0');
        $this->createRepository('indirect', ['require' => ['acme/kit' => '^1.0']], '1.9.0');
        $this->createRepository('none', ['require' => ['laravel/framework' => '^12.0']], null);
    }

    public function testUpgradesTheProjectsThatNeedIt(): void
    {
        [$exitCode, $projects] = $this->upgrade(['--commit' => true, '--check' => ['true']]);

        self::assertSame(0, $exitCode);
        self::assertSame(
            ['dev' => 'success', 'old' => 'success', 'indirect' => 'skipped', 'current' => 'skipped'],
            array_column($projects, 'status', 'name'),
        );
        self::assertSame(
            ['indirect' => 'Only another package requires it', 'current' => 'Already allows 2.1.0'],
            array_filter(array_column($projects, 'reason', 'name')),
        );
        self::assertSame(['package' => 'acme/ui', 'from' => '^1.0', 'to' => '^2.0'], $projects[0]['upgrade']);

        $calls = (string) file_get_contents($this->tmpDir . '/calls');
        self::assertSame(1, substr_count($calls, "\nrequire acme/ui:^2.0 --dev --with-all-dependencies"));
        self::assertSame(1, substr_count($calls, "\nrequire acme/ui:^2.0 --with-all-dependencies"));

        foreach (['old', 'dev'] as $name) {
            $path = $this->tmpDir . '/fleet/' . $name;

            self::assertSame($this->branch, $this->git($path, 'branch', '--show-current'));
            self::assertSame('', $this->git($path, 'status', '--porcelain'));
            self::assertSame("composer.json\ncomposer.lock", $this->git($path, 'show', '--name-only', '--format=', 'HEAD'));
        }

        $message = $this->git($this->tmpDir . '/fleet/old', 'log', '-1', '--format=%B');
        self::assertStringStartsWith("chore(deps): upgrade acme/ui to ^2.0\n\ncomposer.json: acme/ui ^1.0 → ^2.0\n\n- acme/ui: 1.9.0 → 2.1.0\n\nChecks that passed: `true`\n", $message);
        self::assertStringContainsString('Read the upgrade guide of acme/ui before merging.', $message);
        self::assertSame([], $projects[0]['other_files']);

        // Untouched
        self::assertSame('main', $this->git($this->tmpDir . '/fleet/current', 'branch', '--show-current'));
    }

    public function testDryRunChangesNothing(): void
    {
        [$exitCode, $display] = $this->upgradeText(['--dry-run' => true]);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('upgrade acme/ui to ^2.0, latest 2.1.0', $display);
        self::assertMatchesRegularExpression('~old +\^1\.0 +1\.9\.0 +\^2\.0~', $display);
        self::assertMatchesRegularExpression('~dev +\^1\.0 \(dev\) +1\.9\.0 +\^2\.0~', $display);
        self::assertStringContainsString('current — skipped (Already allows 2.1.0)', $display);
        self::assertStringContainsString('Dry run: nothing was changed.', $display);
        self::assertStringNotContainsString('require', (string) file_get_contents($this->tmpDir . '/calls'));
        self::assertSame('main', $this->git($this->tmpDir . '/fleet/old', 'branch', '--show-current'));
    }

    public function testAFailedUpgradeGoesBackToTheOriginalBranch(): void
    {
        touch($this->tmpDir . '/require-fails');

        [$exitCode, $projects] = $this->upgrade(['--commit' => true]);

        self::assertSame(1, $exitCode);
        self::assertSame('failed', $projects[1]['status']);
        self::assertNull($projects[1]['branch']);
        self::assertStringContainsString('could not be resolved', (string) $projects[1]['error']);

        $path = $this->tmpDir . '/fleet/old';
        self::assertSame('main', $this->git($path, 'branch', '--show-current'));
        self::assertSame('', $this->git($path, 'branch', '--list', $this->branch));
    }

    public function testKeepsComposersReasonsWhenVulnerableVersionsAreBlocked(): void
    {
        $reasons = 'acme/kit 1.0 requires acme/base ^1.0 -> found acme/base[1.0.0] but these were not loaded, because they are affected by security advisories ("PKSA-1111-2222-3333").'
            . ' acme/other is locked to version 1.0.';
        $this->fakeComposer("[ \"\$1\" = require ] && { echo '$reasons' >&2; exit 2; }\n" . self::COMPOSER);

        [$exitCode, $projects] = $this->upgrade([]);

        self::assertSame(1, $exitCode);
        self::assertSame('Composer exited with code 2', $projects[1]['reason']);
        self::assertSame($reasons, $projects[1]['error']);
    }

    public function testFailedChecksKeepTheBranchToLookAt(): void
    {
        [$exitCode, $projects] = $this->upgrade(['--check' => ['false']]);

        self::assertSame(1, $exitCode);
        self::assertSame('Check failed: false', $projects[1]['reason']);
        self::assertSame($this->branch, $projects[1]['branch']);

        $path = $this->tmpDir . '/fleet/old';
        self::assertSame($this->branch, $this->git($path, 'branch', '--show-current'));
        self::assertStringContainsString('M composer.json', $this->git($path, 'status', '--porcelain'));
    }

    public function testPullRequest(): void
    {
        [$exitCode, $projects] = $this->upgrade(['--pull-request' => true, '--path' => $this->tmpDir . '/fleet/old']);

        self::assertSame(0, $exitCode);
        self::assertSame('https://example.com/pull/5', $projects[0]['pull_request']);
        self::assertStringStartsWith(
            "pr create --head {$this->branch} --base main --title chore(deps): upgrade acme/ui to ^2.0 --body-file -\ncomposer.json: acme/ui ^1.0 → ^2.0",
            (string) file_get_contents($this->tmpDir . '/created'),
        );

        // The project folder stays as it was, and shows the upgrade as waiting
        $path = $this->tmpDir . '/fleet/old';
        self::assertSame('main', $this->git($path, 'branch', '--show-current'));
        self::assertStringContainsString('"^1.0"', (string) file_get_contents($path . '/composer.json'));
        self::assertSame($this->branch, (new \Orchard\Service\GitGuard())->pendingUpdates($path, 'chore/orchard-update')[0]['branch']);
    }

    public function testAnOlderTargetLeavesNewerConstraintsAlone(): void
    {
        [, $projects] = $this->upgrade(['--to' => '^1.9', '--dry-run' => true]);

        self::assertSame(
            ['dev' => 'DRY_RUN', 'old' => 'DRY_RUN', 'indirect' => 'Only another package requires it', 'current' => 'Already requires ^2.0'],
            array_column($projects, 'reason', 'name'),
        );
    }

    public function testUncommittedChangesSkipAProjectUnlessInACopy(): void
    {
        file_put_contents($this->tmpDir . '/fleet/old/notes.txt', 'work in progress');

        [, $projects] = $this->upgrade(['--dry-run' => true]);
        self::assertSame('DIRTY_GIT', array_column($projects, 'reason', 'name')['old']);

        [, $projects] = $this->upgrade(['--dry-run' => true, '--pull-request' => true]);
        self::assertSame('DRY_RUN', array_column($projects, 'reason', 'name')['old']);
    }

    public function testRefusesWhatItCannotUpgrade(): void
    {
        self::assertStringContainsString('works with Composer packages', $this->upgrade([], 'vite')[2]);
        self::assertStringContainsString('--to must be a Composer constraint', $this->upgrade(['--to' => 'nonsense'])[2]);
        self::assertStringContainsString('--base only works with --pull-request', $this->upgrade(['--base' => 'main'])[2]);
    }

    /**
     * @param array<string, mixed> $options
     * @return array{int, list<array<string, mixed>>, string}
     */
    private function upgrade(array $options, string $package = 'acme/ui'): array
    {
        $tester   = $this->tester();
        $exitCode = $tester->run(['command' => 'upgrade', 'package' => $package, '--path' => $this->tmpDir . '/fleet', '--json' => true, '--no-interaction' => true, ...$options]);
        $result   = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);

        return [$exitCode, $result['projects'] ?? [], $result['error'] ?? ''];
    }

    /**
     * @param array<string, mixed> $options
     * @return array{int, string}
     */
    private function upgradeText(array $options): array
    {
        $tester   = $this->tester();
        $exitCode = $tester->run(['command' => 'upgrade', 'package' => 'acme/ui', '--path' => $this->tmpDir . '/fleet', '--no-interaction' => true, ...$options]);

        return [$exitCode, $tester->getDisplay()];
    }

    private function tester(): ApplicationTester
    {
        $application = new Application(new ConfigLoader(null));
        $application->setAutoExit(false);

        return new ApplicationTester($application);
    }

    /**
     * @param array<string, array<string, string>> $requires
     */
    private function createRepository(string $name, array $requires, ?string $version, bool $dev = false): void
    {
        $path = $this->tmpDir . '/fleet/' . $name;
        mkdir($path, 0755, true);

        $requires['require'] = ['laravel/framework' => '^12.0', ...($requires['require'] ?? [])];
        file_put_contents($path . '/composer.json', json_encode($requires));
        file_put_contents($path . '/composer.lock', json_encode($version === null ? ['packages' => []] : [
            $dev ? 'packages-dev' : 'packages' => [['name' => 'acme/ui', 'version' => $version]],
        ]));

        $this->git($this->tmpDir, 'init', '--bare', "remotes/$name.git");
        $this->git($this->tmpDir . "/remotes/$name.git", 'symbolic-ref', 'HEAD', 'refs/heads/main');
        $this->git($path, 'init');
        $this->git($path, 'config', 'user.name', 'Orchard');
        $this->git($path, 'config', 'user.email', 'test@orchard.dev');
        $this->git($path, 'config', 'commit.gpgsign', 'false');
        $this->git($path, 'config', 'core.hooksPath', '.git/hooks');
        $this->git($path, 'checkout', '-B', 'main');
        $this->git($path, 'add', '.');
        $this->git($path, 'commit', '-m', 'Initial');
        $this->git($path, 'remote', 'add', 'origin', $this->tmpDir . "/remotes/$name.git");
        $this->git($path, 'push', '--set-upstream', 'origin', 'main');
    }

    private function git(string $path, string ...$arguments): string
    {
        return trim((new Process(['git', ...$arguments], $path))->mustRun()->getOutput());
    }
}
