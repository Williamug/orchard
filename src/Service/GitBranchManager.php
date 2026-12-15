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
            $this->rememberBase($path, $branch, $base);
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
     * Remember which branch an update branch is meant for. Also marks it as made by Orchard.
     */
    public function rememberBase(string $path, string $branch, string $base): void
    {
        $this->git($path, 'config', sprintf(self::BASE_SETTING, $branch), $base);
    }

    /**
     * Whether Orchard created this branch, so that an earlier run can be continued on it.
     */
    public function isOwnBranch(string $path, string $branch): bool
    {
        return ($this->git($path, 'config', '--get', sprintf(self::BASE_SETTING, $branch)) ?? '') !== '';
    }

    /**
     * Find the branch that a pull request should be merged into: $target, or else the one that is checked out.
     *
     * The update starts from its state on the remote, so uncommitted changes and commits
     * that were not pushed don't matter, and are never published.
     *
     * @param string|null $target Branch on the remote of the checked out branch, or on "origin"
     * @return array{name: string, remote: string, remoteName: string}|null
     *     Null if no branch is checked out, or if it is not on a remote
     */
    public function getRemoteBase(string $path, ?string $target = null): ?array
    {
        if ($target !== null) {
            $current = $this->getRemoteBase($path);
            $remotes = explode("\n", $this->git($path, 'remote') ?? '');
            $remote  = $current['remote'] ?? (in_array('origin', $remotes, true) ? 'origin' : null);

            return $remote === null ? null : ['name' => $target, 'remote' => $remote, 'remoteName' => $target];
        }

        $base = $this->getCurrentBranch($path);

        // "HEAD" means that no branch is checked out
        if ($base === null || $base === 'HEAD') {
            return null;
        }

        $remote     = $this->git($path, 'config', '--get', "branch.$base.remote");
        $remoteName = $this->git($path, 'config', '--get', "branch.$base.merge");

        // A branch can also track another local branch, shown as remote "."
        if ($remote === null || $remote === '' || $remote === '.' || $remoteName === null || $remoteName === '') {
            return null;
        }

        return ['name' => $base, 'remote' => $remote, 'remoteName' => preg_replace('~^refs/heads/~', '', $remoteName)];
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
