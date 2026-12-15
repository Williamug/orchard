<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\Service\GitGuard;
use Orchard\Tests\RemovesDirectories;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class GitGuardTest extends TestCase
{
    use RemovesDirectories;

    public function testIsRepoReturnsTrueForGitRepository(): void
    {
        $tmpDir = sys_get_temp_dir() . '/orchard_git_' . uniqid();
        mkdir($tmpDir, 0755, true);

        // Initialize a real git repository
        (new Process(['git', 'init'], $tmpDir))->run();

        $guard = new GitGuard();
        self::assertTrue($guard->isRepo($tmpDir));

        $this->removeDir($tmpDir);
    }

    public function testIsRepoReturnsFalseForNonGitDirectory(): void
    {
        $tmpDir = sys_get_temp_dir() . '/orchard_nogit_' . uniqid();
        mkdir($tmpDir, 0755, true);

        $guard = new GitGuard();
        self::assertFalse($guard->isRepo($tmpDir));

        $this->removeDir($tmpDir);
    }

    public function testIsCleanReturnsTrueForCleanRepo(): void
    {
        $tmpDir = sys_get_temp_dir() . '/orchard_clean_' . uniqid();
        mkdir($tmpDir, 0755, true);

        (new Process(['git', 'init'], $tmpDir))->run();
        (new Process(['git', 'config', 'user.email', 'test@orchard.dev'], $tmpDir))->run();
        (new Process(['git', 'config', 'user.name', 'Orchard Test'], $tmpDir))->run();

        // Empty repo with no commits — git status --porcelain returns empty
        $guard = new GitGuard();
        self::assertTrue($guard->isClean($tmpDir));

        $this->removeDir($tmpDir);
    }

    public function testIsCleanReturnsFalseForDirtyRepo(): void
    {
        $tmpDir = sys_get_temp_dir() . '/orchard_dirty_' . uniqid();
        mkdir($tmpDir, 0755, true);

        (new Process(['git', 'init'], $tmpDir))->run();
        (new Process(['git', 'config', 'user.email', 'test@orchard.dev'], $tmpDir))->run();
        (new Process(['git', 'config', 'user.name', 'Orchard Test'], $tmpDir))->run();

        // Add an uncommitted file
        file_put_contents($tmpDir . '/dirty.txt', 'uncommitted change');

        $guard = new GitGuard();
        self::assertFalse($guard->isClean($tmpDir));

        $this->removeDir($tmpDir);
    }

    public function testUncommittedFilesAndCommitDates(): void
    {
        $tmpDir = sys_get_temp_dir() . '/orchard_activity_' . uniqid();
        mkdir($tmpDir . '/app', 0755, true);
        $git = static fn (string ...$arguments) => (new Process(['git', '-c', 'user.name=Orchard', '-c', 'user.email=test@orchard.dev', ...$arguments], $tmpDir, ['GIT_COMMITTER_DATE' => '2026-01-02T03:04:05+03:00']))->mustRun();

        $guard = new GitGuard();
        $git('init');
        self::assertNull($guard->lastCommitDate($tmpDir));

        file_put_contents($tmpDir . '/app/composer.lock', '{}');
        file_put_contents($tmpDir . '/app/kept.txt', 'a');
        file_put_contents($tmpDir . '/app/gone.txt', 'a');
        $git('add', '.');
        $git('commit', '-m', 'Initial');

        file_put_contents($tmpDir . '/app/kept.txt', 'b');
        unlink($tmpDir . '/app/gone.txt');
        file_put_contents($tmpDir . '/app/new file.txt', 'c');
        mkdir($tmpDir . '/app/Http');
        file_put_contents($tmpDir . '/app/Http/Controller.php', 'd');

        $files = $guard->uncommittedFiles($tmpDir . '/app');
        usort($files, static fn (array $a, array $b) => $a['path'] <=> $b['path']);

        // Paths are relative to the repository, whichever folder is asked
        self::assertSame([
            ['path' => 'app/Http/Controller.php', 'state' => 'new'],
            ['path' => 'app/gone.txt', 'state' => 'deleted'],
            ['path' => 'app/kept.txt', 'state' => 'changed'],
            ['path' => 'app/new file.txt', 'state' => 'new'],
        ], $files);
        self::assertSame('2026-01-02T03:04:05+03:00', $guard->lastCommitDate($tmpDir . '/app'));
        self::assertSame('2026-01-02T03:04:05+03:00', $guard->lastCommitDate($tmpDir . '/app', ['composer.lock', 'package-lock.json']));
        self::assertNull($guard->lastCommitDate($tmpDir . '/app', ['package-lock.json']));
        self::assertNull($guard->uncommittedFiles(sys_get_temp_dir()));

        $this->removeDir($tmpDir);
    }

    public function testGetRootFindsContainingRepository(): void
    {
        $tmpDir = sys_get_temp_dir() . '/orchard_root_' . uniqid();
        mkdir($tmpDir . '/apps/api', 0755, true);

        $guard = new GitGuard();
        self::assertNull($guard->getRoot($tmpDir . '/apps/api'));

        (new Process(['git', 'init'], $tmpDir))->run();
        self::assertSame(realpath($tmpDir), realpath((string) $guard->getRoot($tmpDir . '/apps/api')));

        $this->removeDir($tmpDir);
    }
}
