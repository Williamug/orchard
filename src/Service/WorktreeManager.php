<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\Exception\OrchardException;
use Symfony\Component\Process\Process;

/**
 * Separate working copies of repositories, so that an update for a pull request
 * never touches the project folder, its uncommitted work or its installed packages.
 *
 * Each copy starts from the remote state of the branch the pull request is for.
 */
class WorktreeManager
{
    // Nobody can see a question that git asks
    private const ENV = ['GIT_TERMINAL_PROMPT' => '0'];

    /** Larger ignored files are data, such as a database, rather than settings */
    private const MAX_COPIED_BYTES = 1024 * 1024;

    /** @var array<string, array{dir: string, branch: string, start: string, base: array{name: string, remote: string, remoteName: string}}> By repository root */
    private array $open = [];

    private readonly string $directory;

    public function __construct(
        private readonly GitBranchManager $branches,
        ?string $directory = null,
    ) {
        $this->directory = $directory ?? sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'orchard-worktrees';
    }

    /**
     * Create a working copy on the update branch, or return the one already created.
     *
     * A new update branch starts from the remote state of the branch that is checked out.
     * An update branch that Orchard created earlier is continued.
     *
     * @param array{name: string, remote: string, remoteName: string} $base
     * @return string Directory of the copy
     * @throws OrchardException if git fails
     */
    public function open(string $root, string $branch, array $base, int $timeout = 0): string
    {
        if (isset($this->open[$root])) {
            return $this->open[$root]['dir'];
        }

        $this->git($root, $timeout, 'fetch', '--no-tags', $base['remote'], 'refs/heads/' . $base['remoteName']);
        $start = $this->git($root, 0, 'rev-parse', 'FETCH_HEAD^{commit}');

        $this->removeLeftovers($root, $branch);

        $dir = $this->directory . DIRECTORY_SEPARATOR . basename($root) . '-' . bin2hex(random_bytes(4));
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw OrchardException::worktreeFailed('Could not create ' . $this->directory);
        }

        if ($this->branches->branchExists($root, $branch)) {
            $this->git($root, 0, 'worktree', 'add', $dir, $branch);
        } else {
            $this->git($root, 0, 'worktree', 'add', '-b', $branch, $dir, $start);
            $this->branches->rememberBase($root, $branch, $base['name']);
        }

        $this->open[$root] = ['dir' => $dir, 'branch' => $branch, 'start' => $start, 'base' => $base];

        return $dir;
    }

    /**
     * Where a project is in the working copy of its repository.
     */
    public function pathFor(string $root, string $projectPath): string
    {
        $dir = $this->open[$root]['dir'] ?? throw new \LogicException("No working copy for $root");

        // Asks git, because the two paths can be spelled differently, for example through a link
        $prefix = rtrim($this->tryGit($projectPath, 'rev-parse', '--show-prefix') ?? '', '/');

        return $prefix === '' ? $dir : $dir . '/' . $prefix;
    }

    /**
     * The commit that the update branch is compared with: the remote state of its base.
     */
    public function start(string $root): ?string
    {
        return $this->open[$root]['start'] ?? null;
    }

    /**
     * The branch that the pull request is for.
     *
     * @return array{name: string, remote: string, remoteName: string}|null
     */
    public function base(string $root): ?array
    {
        return $this->open[$root]['base'] ?? null;
    }

    /**
     * Copy the files at the top of the project that git ignores, such as .env or boost.json.
     *
     * Composer scripts and checks can need them. Being ignored, they can never end up in a commit.
     */
    public function copyEnvironment(string $projectPath, string $target): void
    {
        $list = $this->tryGit($projectPath, 'ls-files', '-z', '--others', '--ignored', '--exclude-standard', '--directory', '--', '.');

        foreach (explode("\0", $list ?? '') as $file) {
            $source = $projectPath . DIRECTORY_SEPARATOR . $file;

            // Directories are listed with a slash, and are left out
            if (
                $file === '' || str_contains($file, '/') || is_link($source) || !is_file($source)
                || filesize($source) > self::MAX_COPIED_BYTES || file_exists($target . DIRECTORY_SEPARATOR . $file)
            ) {
                continue;
            }

            copy($source, $target . DIRECTORY_SEPARATOR . $file);
        }
    }

    /**
     * Remove the working copy. The update branch stays if it has commits that the remote lacks.
     */
    public function close(string $root): void
    {
        $copy = $this->open[$root] ?? null;

        if ($copy === null) {
            return;
        }

        unset($this->open[$root]);

        // Also removes what the update installed. Only if git couldn't, the folder is removed here.
        if ($this->tryGit($root, 'worktree', 'remove', '--force', $copy['dir']) === null) {
            $this->removeDirectory($copy['dir']);
        }

        $this->tryGit($root, 'worktree', 'prune');

        if ($this->tryGit($root, 'rev-list', '--count', $copy['start'] . '..' . $copy['branch']) === '0') {
            $this->tryGit($root, 'branch', '--delete', '--force', $copy['branch']);
        }
    }

    public function closeAll(): void
    {
        foreach (array_keys($this->open) as $root) {
            $this->close($root);
        }
    }

    /**
     * A run that was stopped can leave a copy behind, which keeps the branch checked out.
     */
    private function removeLeftovers(string $root, string $branch): void
    {
        $this->tryGit($root, 'worktree', 'prune');
        $list = $this->tryGit($root, 'worktree', 'list', '--porcelain') ?? '';
        $mine = realpath($this->directory) ?: $this->directory;

        foreach (preg_split('/\R\R/', $list) ?: [] as $entry) {
            if (
                preg_match('/^worktree (.+)$/m', $entry, $path) === 1
                && str_contains($entry, "\nbranch refs/heads/$branch")
                && str_starts_with(realpath($path[1]) ?: $path[1], $mine)
            ) {
                $this->tryGit($root, 'worktree', 'remove', '--force', $path[1]);
            }
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        // Links are removed, never followed
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($dir);
    }

    /**
     * @throws OrchardException with git's error
     */
    private function git(string $path, int $timeout, string ...$arguments): string
    {
        $process = new Process(['git', ...$arguments], $path, self::ENV, timeout: $timeout ?: null);

        if ($process->run() !== 0) {
            throw OrchardException::worktreeFailed(trim($process->getErrorOutput()) ?: 'git exited with code ' . $process->getExitCode());
        }

        return trim($process->getOutput());
    }

    private function tryGit(string $path, string ...$arguments): ?string
    {
        $process = new Process(['git', ...$arguments], $path, self::ENV);

        return $process->run() === 0 ? trim($process->getOutput()) : null;
    }
}
