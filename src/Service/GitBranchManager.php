<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\Exception\OrchardException;
use Symfony\Component\Process\Process;

class GitBranchManager
{
    // Kept in the repository's git configuration, which forgets it when the branch is deleted
    private const BASE_SETTING = 'branch.%s.orchard-base';

    public function branchExists(string $path, string $branch): bool
    {
        $process = new Process(
            command: ['git', 'branch', '--list', $branch],
            cwd: $path,
        );

        $process->run();

        return $process->isSuccessful()
            && trim($process->getOutput()) !== '';
    }

    /**
     * Create a branch, check it out and remember where it started.
     *
     * @throws OrchardException if git refuses, for example because the branch exists
     */
    public function createBranch(string $path, string $branch): void
    {
        $base    = $this->getCurrentBranch($path);
        $process = new Process(
            command: ['git', 'checkout', '-b', $branch],
            cwd: $path,
        );

        $process->run();

        if (!$process->isSuccessful()) {
            throw OrchardException::branchFailed($branch, trim($process->getErrorOutput()));
        }

        if ($base !== null) {
            $this->git($path, 'config', sprintf(self::BASE_SETTING, $branch), $base);
        }
    }

    public function getCurrentBranch(string $path): ?string
    {
        $process = new Process(
            command: ['git', 'rev-parse', '--abbrev-ref', 'HEAD'],
            cwd: $path,
        );

        $process->run();

        if (!$process->isSuccessful()) {
            return null;
        }

        $branch = trim($process->getOutput());

        return $branch !== '' ? $branch : null;
    }

    /**
     * Find the branch that an update branch should be merged into.
     *
     * A pull request contains every commit that its base lacks on the remote. Without
     * this check, it could publish local commits that have nothing to do with the update.
     *
     * @return array{name: string, remote: string, remoteName: string}|null
     *     Null if it is unknown, is not on a remote or has commits that were not pushed
     */
    public function getPushedBase(string $path, string $updateBranch): ?array
    {
        $current = $this->getCurrentBranch($path);
        $base    = $current === $updateBranch
            ? $this->git($path, 'config', '--get', sprintf(self::BASE_SETTING, $updateBranch))
            : $current;

        // "HEAD" means that no branch is checked out
        if ($base === null || $base === '' || $base === 'HEAD') {
            return null;
        }

        $remote     = $this->git($path, 'config', '--get', "branch.$base.remote");
        $remoteName = $this->git($path, 'config', '--get', "branch.$base.merge");

        // A branch can also track another local branch, shown as remote "."
        if ($remote === null || $remote === '.' || $remoteName === null) {
            return null;
        }

        return $this->git($path, 'rev-list', '--count', "$base@{upstream}..$base") === '0'
            ? ['name' => $base, 'remote' => $remote, 'remoteName' => preg_replace('~^refs/heads/~', '', $remoteName)]
            : null;
    }

    /**
     * Return to the base branch, and optionally delete the update branch if it has no commits of its own.
     */
    public function leave(string $path, string $updateBranch, string $base, bool $delete): void
    {
        if ($this->git($path, 'checkout', $base, '--') !== null && $delete) {
            $this->git($path, 'branch', '--delete', $updateBranch);
        }
    }

    /**
     * @return string|null The output, or null if git failed
     */
    private function git(string $path, string ...$arguments): ?string
    {
        $process = new Process(['git', ...$arguments], $path);

        return $process->run() === 0 ? trim($process->getOutput()) : null;
    }
}
