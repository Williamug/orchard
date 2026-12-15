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

/**
 * Commits and pushes between real repositories. Only composer and gh are replaced.
 */
#[RequiresOperatingSystem('Linux|Darwin')]
class PublishUpdateTest extends TestCase
{
    use FakesComposer;

    private const UPDATE = <<<'SH'
        echo '{"packages": [{"name": "acme/lib", "version": "2.0"}]}' > composer.lock
        mkdir -p public && echo new > 'public/new file.js'
        SH;

    private const GH = <<<'SH'
        #!/bin/sh
        dir=$(dirname "$0")
        case "$1 $2" in
            "auth token") [ ! -f "$dir/logged-out" ] ;;
            "pr list") cat "$dir/open-prs" 2>/dev/null || echo '[]' ;;
            "pr create") [ -f "$dir/pr-fails" ] && { echo 'API is down' >&2; exit 1; }
                { echo "$*"; cat; } >> "$dir/created"; echo 'https://example.com/pull/1' ;;
        esac
        SH;

    private string $branch;

    protected function setUp(): void
    {
        $this->tmpDir       = sys_get_temp_dir() . '/orchard_composer_' . uniqid();
        $this->originalPath = (string) getenv('PATH');
        mkdir($this->tmpDir);
        putenv('PATH=' . $this->tmpDir . PATH_SEPARATOR . $this->originalPath);

        file_put_contents($this->tmpDir . '/gh', self::GH);
        chmod($this->tmpDir . '/gh', 0755);
        $this->fakeComposer(self::UPDATE);
        $this->branch = 'chore/orchard-update-' . date('Y-m-d');
    }

    public function testCommitContainsOnlyWhatComposerChanged(): void
    {
        $app = $this->createRepository('app');

        [$exitCode, $projects] = $this->update(['--commit' => true, '--check' => ['echo x > leftover.log']]);

        self::assertSame(0, $exitCode);
        self::assertSame($this->git($app, 'rev-parse', '--short', 'HEAD'), $projects[0]['commit']);
        self::assertSame('main', $this->git($app, 'branch', '--show-current'));
        self::assertSame("composer.lock\npublic/new file.js", $this->git($app, 'show', '--format=', '--name-only', 'HEAD'));
        self::assertSame('?? leftover.log', $this->git($app, 'status', '--porcelain'));
        self::assertSame(
            "chore(deps): update Composer dependencies\n\n- acme/lib: 1.0 → 2.0\n\n"
                . "Also changed while Composer ran, usually by its scripts:\n\n- public/new file.js",
            $this->git($app, 'log', '-1', '--format=%B'),
        );
        self::assertSame(['public/new file.js'], $projects[0]['other_files']);
        // Nothing is pushed
        self::assertSame('1', $this->git($app, 'rev-list', '--count', 'origin/main..main'));
    }

    public function testNpmChangesAreCommittedWithComposers(): void
    {
        $app = $this->createRepository('app', files: [
            'package.json'      => '{"devDependencies": {"vite": "^5.0"}}',
            'package-lock.json' => '{"packages": {"node_modules/vite": {"version": "5.0.0"}, "node_modules/esbuild": {"version": "0.19.0"}}}',
        ]);
        file_put_contents($this->tmpDir . '/npm', "#!/bin/sh\n[ \"\$1\" = update ] || exit 9\n"
            . "echo '{\"packages\": {\"node_modules/vite\": {\"version\": \"5.4.0\"}, \"node_modules/esbuild\": {\"version\": \"0.21.0\"}}}' > package-lock.json\n");
        chmod($this->tmpDir . '/npm', 0755);

        [$exitCode, $projects] = $this->update(['--commit' => true, '--npm' => true]);

        self::assertSame(0, $exitCode, json_encode($projects));
        self::assertSame("composer.lock\npackage-lock.json\npublic/new file.js", $this->git($app, 'show', '--format=', '--name-only', 'HEAD'));
        self::assertSame(
            "chore(deps): update Composer and npm dependencies\n\n- acme/lib: 1.0 → 2.0\n\nnpm:\n- vite: 5.0.0 → 5.4.0\n- 1 other npm package(s)\n\n"
                . "Also changed while Composer ran, usually by its scripts:\n\n- public/new file.js",
            $this->git($app, 'log', '-1', '--format=%B'),
        );
        self::assertSame(['public/new file.js'], $projects[0]['other_files']);
        self::assertSame(['composer', 'npm', 'npm'], array_column($projects[0]['changes'], 'manager'));
    }

    public function testOnlyNpmLeavesComposerAlone(): void
    {
        $app = $this->createNpmRepository('app');

        [$exitCode, $projects] = $this->update(['--commit' => true, '--only' => 'npm']);

        self::assertSame(0, $exitCode, json_encode($projects));
        self::assertSame('package-lock.json', $this->git($app, 'show', '--format=', '--name-only', 'HEAD'));
        self::assertSame("chore(deps): update npm dependencies\n\n- vite: 5.0.0 → 5.4.0", $this->git($app, 'log', '-1', '--format=%B'));
    }

    public function testGuidedUpdateAsksWhatToUpdate(): void
    {
        $this->createNpmRepository('app');

        $both = $this->updateInTerminal(['--interactive' => true], ['app', '', 'no']);
        self::assertStringContainsString('Update Composer packages, npm packages (in 1 of the 1 selected projects), or both? [both]', $both);
        self::assertStringContainsString('then "npm update" in projects with a package-lock.json', $both);

        $npm = $this->updateInTerminal(['--interactive' => true], ['app', 'npm', 'no']);
        self::assertStringContainsString('only npm packages, with "npm update"', $npm);

        $composer = $this->updateInTerminal(['--interactive' => true], ['app', 'composer', 'no']);
        self::assertStringNotContainsString('npm update', $composer);

        // An option answers the question
        $option = $this->updateInTerminal(['--interactive' => true, '--no-npm' => true], ['app', 'no']);
        self::assertStringNotContainsString('npm packages (in', $option);
    }

    #[TestWith([['--only' => 'yarn'], '--only must be composer or npm'])]
    #[TestWith([['--only' => 'composer', '--npm' => true], '--only=composer cannot be combined with --npm'])]
    #[TestWith([['--only' => 'npm', '--no-npm' => true], '--only=npm cannot be combined with --no-npm'])]
    #[TestWith([['--only' => 'npm', '--package' => ['acme/lib']], '--package cannot be combined with --only=npm'])]
    public function testConflictingPackageManagerOptions(array $options, string $message): void
    {
        $this->createRepository('app');
        $this->fakeNpm('');

        [$exitCode, , $error] = $this->update($options);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString($message, $error);
    }

    public function testNpmCannotBeLimitedToComposerPackages(): void
    {
        $this->createRepository('app');
        file_put_contents($this->tmpDir . '/npm', "#!/bin/sh\n");
        chmod($this->tmpDir . '/npm', 0755);

        [$exitCode, , $error] = $this->update(['--npm' => true, '--package' => ['acme/lib']]);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('--package cannot be combined with --npm', $error);
    }

    public function testNothingIsCommittedUnlessAsked(): void
    {
        $app = $this->createRepository('app');

        $this->update([]);

        self::assertSame('1', $this->git($app, 'rev-list', '--count', 'HEAD'));
    }

    public function testFailedChecksAreNotPublished(): void
    {
        $app = $this->createRepository('app');

        [$exitCode, $projects] = $this->update(['--pull-request' => true, '--check' => ['exit 1']]);

        self::assertSame(1, $exitCode);
        self::assertNull($projects[0]['commit']);
        self::assertNull($projects[0]['pull_request']);
        self::assertSame('1', $this->git($app, 'rev-list', '--count', 'HEAD'));
        self::assertSame('', $this->git($app, 'ls-remote', 'origin', $this->branch));
    }

    public function testFailedCommitIsReported(): void
    {
        $app = $this->createRepository('app');
        file_put_contents($app . '/.git/hooks/pre-commit', "#!/bin/sh\necho 'Hook says no'\nexit 1\n");
        chmod($app . '/.git/hooks/pre-commit', 0755);

        [$exitCode, $projects] = $this->update(['--commit' => true]);

        self::assertSame(1, $exitCode);
        self::assertSame('Commit failed', $projects[0]['reason']);
        self::assertSame('Hook says no', $projects[0]['error']);
    }

    public function testPullRequest(): void
    {
        $app  = $this->createRepository('app');
        $main = $this->git($app, 'rev-parse', 'main');

        [$exitCode, $projects] = $this->update(['--pull-request' => true]);

        self::assertSame(0, $exitCode);
        self::assertSame('https://example.com/pull/1', $projects[0]['pull_request']);
        self::assertStringStartsWith(
            "pr create --head {$this->branch} --base main --title chore(deps): update Composer dependencies --body-file -\n- acme/lib",
            (string) file_get_contents($this->tmpDir . '/created'),
        );
        self::assertStringContainsString($this->git($app, 'rev-parse', $this->branch), $this->git($app, 'ls-remote', 'origin', $this->branch));
        // The main branch is checked out again, and untouched here and on the remote
        self::assertSame('main', $this->git($app, 'branch', '--show-current'));
        self::assertSame($main, $this->git($app, 'rev-parse', 'main'));
        self::assertStringStartsWith($main, $this->git($app, 'ls-remote', 'origin', 'refs/heads/main'));

        // Noted for the dashboards, which show the update as waiting
        self::assertSame('https://example.com/pull/1', $this->git($app, 'config', "branch.{$this->branch}.orchard-pull-request"));
        self::assertSame(
            [['branch' => $this->branch, 'pull_request' => 'https://example.com/pull/1']],
            array_map(static fn (array $update) => array_diff_key($update, ['date' => 0]), (new \Orchard\Service\GitGuard())->pendingUpdates($app, 'chore/orchard-update')),
        );
    }

    public function testWarnsWhenThePullRequestIsNotForTheDefaultBranch(): void
    {
        $this->createRepository('usual');
        $feature = $this->createRepository('feature');
        $this->git($feature, 'checkout', '-b', 'feature/x');
        $this->git($feature, 'push', '--set-upstream', 'origin', 'feature/x');

        $display = $this->updateInTerminal(['--dry-run' => true]);

        self::assertStringContainsString('feature — pull request into feature/x, not the default branch main', $display);
        self::assertStringNotContainsString('usual — pull request', $display);

        $display = $this->updateInTerminal(['--interactive' => true], ['usual, feature', 'no']);

        self::assertStringContainsString("feature will be updated\n      pull request into feature/x, not the default branch main", $display);
        self::assertStringContainsString("usual will be updated\n      pull request into main\n", $display);

        [, $projects] = $this->update(['--pull-request' => true]);

        self::assertSame(['feature/x', 'main'], array_column($projects, 'base'));
    }

    public function testNamesOtherCommittedFiles(): void
    {
        $this->createRepository('app');

        $display = $this->updateInTerminal([]);

        self::assertStringContainsString('also changed while Composer ran: public/new file.js', $display);
    }

    public function testUncommittedWorkIsLeftAlone(): void
    {
        $app = $this->createRepository('app', gitignore: ".env\nboost.json\nvendor/\nbig.sqlite\n");
        file_put_contents($app . '/boost.json', '{}');
        file_put_contents($app . '/big.sqlite', str_repeat('x', 2 * 1024 * 1024));
        file_put_contents($app . '/composer.json', '{"require": {"laravel/framework": "^12.0"}, "work": "in progress"}');
        file_put_contents($app . '/notes.txt', 'draft');
        file_put_contents($app . '/.env', 'APP_KEY=secret');
        mkdir($app . '/vendor');
        touch($app . '/vendor/.keep');
        $status = $this->git($app, 'status', '--porcelain');
        $main   = $this->git($app, 'rev-parse', 'main');

        [$exitCode, $projects] = $this->update(['--pull-request' => true, '--check' => ['grep -q APP_KEY .env', 'test -f boost.json', 'test ! -e big.sqlite', 'test ! -e vendor/.keep']]);

        self::assertSame(0, $exitCode, (string) json_encode($projects));
        self::assertSame('https://example.com/pull/1', $projects[0]['pull_request']);
        // The folder is exactly as it was
        self::assertSame($status, $this->git($app, 'status', '--porcelain'));
        self::assertSame('main', $this->git($app, 'branch', '--show-current'));
        self::assertSame($main, $this->git($app, 'rev-parse', 'main'));
        self::assertStringContainsString('"version": "1.0"', (string) file_get_contents($app . '/composer.lock'));
        self::assertFileDoesNotExist($app . '/public/new file.js');
        // Only the update is published, without the work in progress or the environment file
        self::assertSame(
            "composer.lock\npublic/new file.js",
            $this->git($app, 'log', '-1', '--format=', '--name-only', "origin/{$this->branch}"),
        );
        $this->assertNoCopiesLeft($app);
    }

    public function testUnpushedCommitsAreNeverPublished(): void
    {
        $ahead = $this->createRepository('ahead');
        $this->git($ahead, 'commit', '--allow-empty', '-m', 'Private work');
        $this->git($this->createRepository('detached'), 'checkout', '--detach');
        $this->git($this->createRepository('local'), 'checkout', '-b', 'local-only');

        [$exitCode, $projects] = $this->update(['--pull-request' => true]);

        self::assertSame(0, $exitCode);
        self::assertSame([null, 'UNPUSHED_BASE', 'UNPUSHED_BASE'], array_column($projects, 'reason'));
        self::assertSame(
            'chore(deps): update Composer dependencies',
            $this->git($ahead, 'log', '--format=%s', "origin/main..origin/{$this->branch}"),
        );
        self::assertSame('Private work', $this->git($ahead, 'log', '-1', '--format=%s', 'main'));
    }

    public function testFailedPullRequestCanBeResumed(): void
    {
        $app = $this->createRepository('app');
        touch($this->tmpDir . '/pr-fails');

        [$exitCode, $projects] = $this->update(['--pull-request' => true]);

        self::assertSame(1, $exitCode);
        self::assertSame('Pull request failed', $projects[0]['reason']);
        self::assertSame('API is down', $projects[0]['error']);
        // The pushed update branch is kept, and the folder stays on its branch
        self::assertSame('main', $this->git($app, 'branch', '--show-current'));
        self::assertSame('1', $this->git($app, 'rev-list', '--count', "main..{$this->branch}"));
        $this->assertNoCopiesLeft($app);

        unlink($this->tmpDir . '/pr-fails');
        [$exitCode, $projects] = $this->update(['--pull-request' => true]);

        self::assertSame(0, $exitCode);
        self::assertSame('https://example.com/pull/1', $projects[0]['pull_request']);
        self::assertSame('1', $this->git($app, 'rev-list', '--count', "main..origin/{$this->branch}"));
    }

    public function testCopyLeftByAStoppedRunIsReplaced(): void
    {
        $app  = $this->createRepository('app');
        $left = sys_get_temp_dir() . '/orchard-worktrees/stopped-' . uniqid();
        $this->git($app, 'worktree', 'add', '-b', $this->branch, $left, 'main');
        $this->git($app, 'config', "branch.{$this->branch}.orchard-base", 'main');

        [$exitCode, $projects] = $this->update(['--pull-request' => true]);

        self::assertSame(0, $exitCode, (string) json_encode($projects));
        self::assertSame('https://example.com/pull/1', $projects[0]['pull_request']);
        self::assertDirectoryDoesNotExist($left);
        $this->assertNoCopiesLeft($app);
    }

    public function testPullRequestForAnotherBranchWithoutSwitching(): void
    {
        $app = $this->createRepository('app');
        $this->git($app, 'push', 'origin', 'main:develop');
        $this->git($app, 'checkout', '-b', 'feature/x');
        file_put_contents($app . '/notes.txt', 'draft');

        [$exitCode, $projects] = $this->update(['--pull-request' => true, '--base' => 'develop']);

        self::assertSame(0, $exitCode, (string) json_encode($projects));
        self::assertSame('develop', $projects[0]['base']);
        self::assertStringContainsString('--base develop', (string) file_get_contents($this->tmpDir . '/created'));
        self::assertSame('feature/x', $this->git($app, 'branch', '--show-current'));
        self::assertSame('?? notes.txt', $this->git($app, 'status', '--porcelain'));
    }

    #[\PHPUnit\Framework\Attributes\TestWith([['--base' => 'main']])]
    #[\PHPUnit\Framework\Attributes\TestWith([['--pull-request' => true, '--base' => '--upload-pack=x']])]
    #[\PHPUnit\Framework\Attributes\TestWith([['--pull-request' => true, '--base' => 'main..evil']])]
    public function testInvalidBase(array $options): void
    {
        $this->createRepository('app');

        [$exitCode, , $error] = $this->update($options);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('--base', $error);
    }

    public function testBranchOfSomeoneElseIsNotUsed(): void
    {
        $app = $this->createRepository('app');
        $this->git($app, 'branch', $this->branch);

        [, $projects] = $this->update(['--pull-request' => true]);

        self::assertSame('BRANCH_EXISTS', $projects[0]['reason']);
    }

    public function testExistingPullRequestIsReusedButNotFromForks(): void
    {
        $this->createRepository('app');
        file_put_contents($this->tmpDir . '/open-prs', json_encode([
            ['url' => 'https://example.com/fork', 'isCrossRepository' => true],
            ['url' => 'https://example.com/ours', 'isCrossRepository' => false],
        ]));

        [, $projects] = $this->update(['--pull-request' => true]);

        self::assertSame('https://example.com/ours', $projects[0]['pull_request']);
        self::assertFileDoesNotExist($this->tmpDir . '/created');
    }

    public function testNoPullRequestWithoutChanges(): void
    {
        $app = $this->createRepository('app');
        $this->fakeComposer('exit 0');

        [$exitCode, $projects] = $this->update(['--pull-request' => true]);

        self::assertSame(0, $exitCode);
        self::assertNull($projects[0]['pull_request']);
        self::assertSame('main', $this->git($app, 'branch', '--format=%(refname:short)'));
        $this->assertNoCopiesLeft($app);
    }

    public function testProjectsInOneRepositoryShareAPullRequest(): void
    {
        $repository = $this->createRepository('mono', ['', '/api']);
        $this->fakeComposer(self::UPDATE);

        [, $projects] = $this->update(['--pull-request' => true, '--recursive' => true]);

        self::assertCount(2, $projects);
        self::assertSame(array_fill(0, 2, 'https://example.com/pull/1'), array_column($projects, 'pull_request'));
        self::assertSame(
            "chore(deps): update Composer dependencies in api\nchore(deps): update Composer dependencies",
            $this->git($repository, 'log', '--reverse', '--format=%s', "main..{$this->branch}"),
        );
        // The outer project leaves out the files of the one inside it
        self::assertSame(
            "composer.lock\npublic/new file.js",
            $this->git($repository, 'log', '-1', '--format=', '--name-only', $this->branch),
        );
        self::assertSame(1, substr_count((string) file_get_contents($this->tmpDir . '/created'), 'pr create'));
    }

    public function testStopsEarlyWithoutGitHubLogin(): void
    {
        $app = $this->createRepository('app');
        touch($this->tmpDir . '/logged-out');

        [$exitCode, , $error] = $this->update(['--pull-request' => true]);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('gh auth login', $error);
        self::assertSame('', $this->git($app, 'status', '--porcelain'));
    }

    public function testDryRunPublishesNothing(): void
    {
        $app = $this->createRepository('app');

        [$exitCode, $projects] = $this->update(['--pull-request' => true, '--dry-run' => true]);

        self::assertSame(0, $exitCode);
        self::assertSame('DRY_RUN', $projects[0]['reason']);
        self::assertSame('main', $this->git($app, 'branch', '--format=%(refname:short)'));
    }

    /**
     * @return array{int, list<array<string, mixed>>, string}
     */
    private function update(array $options): array
    {
        $application = new Application(new ConfigLoader(null));
        $application->setAutoExit(false);

        $tester   = new ApplicationTester($application);
        $exitCode = $tester->run(['command' => 'update', '--path' => $this->tmpDir . '/fleet', '--json' => true, ...$options]);
        $result   = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);

        return [$exitCode, $result['projects'] ?? [], $result['error'] ?? ''];
    }

    private function updateInTerminal(array $options, array $answers = []): string
    {
        $application = new Application(new ConfigLoader(null));
        $application->setAutoExit(false);

        $tester = new ApplicationTester($application);
        $tester->setInputs($answers);
        $tester->run(
            ['command' => 'update', '--path' => $this->tmpDir . '/fleet', '--pull-request' => true, ...$options],
            ['interactive' => $answers !== []],
        );

        return $tester->getDisplay();
    }

    /**
     * @param list<string> $projects Directories with a Laravel project
     */
    /**
     * A repository whose package-lock.json locks vite 5.0.0, with an npm that updates it to 5.4.0.
     */
    private function createNpmRepository(string $name): string
    {
        $this->fakeNpm(<<<'SH'
            echo '{"packages": {"node_modules/vite": {"version": "5.4.0"}}}' > package-lock.json
            SH);

        return $this->createRepository($name, files: [
            'package.json'      => '{"devDependencies": {"vite": "^5.0"}}',
            'package-lock.json' => '{"packages": {"node_modules/vite": {"version": "5.0.0"}}}',
        ]);
    }

    private function fakeNpm(string $script): void
    {
        file_put_contents($this->tmpDir . '/npm', "#!/bin/sh\n" . $script . "\n");
        chmod($this->tmpDir . '/npm', 0755);
    }

    private function createRepository(string $name, array $projects = [''], string $gitignore = '', array $files = []): string
    {
        $path = $this->tmpDir . '/fleet/' . $name;

        foreach ($projects as $project) {
            mkdir($path . $project, 0755, true);
            file_put_contents($path . $project . '/composer.json', '{"require": {"laravel/framework": "^12.0"}}');
            file_put_contents($path . $project . '/composer.lock', '{"packages": [{"name": "acme/lib", "version": "1.0"}]}');
        }

        foreach ($files as $file => $content) {
            file_put_contents($path . '/' . $file, $content);
        }

        if ($gitignore !== '') {
            file_put_contents($path . '/.gitignore', $gitignore);
        }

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

        return $path;
    }

    private function assertNoCopiesLeft(string $repository): void
    {
        self::assertSame(1, substr_count($this->git($repository, 'worktree', 'list', '--porcelain'), 'worktree '));
    }

    private function git(string $path, string ...$arguments): string
    {
        return trim((new Process(['git', ...$arguments], $path))->mustRun()->getOutput());
    }
}
