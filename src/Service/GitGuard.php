<?php

declare(strict_types=1);

namespace Orchard\Service;

use Symfony\Component\Process\Process;

class GitGuard
{
    /** Where Orchard notes the pull request of an update branch, in the repository's git config */
    public const PULL_REQUEST_KEY = 'orchard-pull-request';

    public function isRepo(string $path): bool
    {
        $process = new Process(
            command: ['git', 'rev-parse', '--is-inside-work-tree'],
            cwd: $path,
        );

        $process->run();

        return $process->isSuccessful()
            && trim($process->getOutput()) === 'true';
    }

    /**
     * Absolute path of the repository containing $path, or null if there is none.
     */
    public function getRoot(string $path): ?string
    {
        $process = new Process(
            command: ['git', 'rev-parse', '--show-toplevel'],
            cwd: $path,
        );

        $process->run();

        $root = rtrim($process->getOutput(), "\r\n");

        return $process->isSuccessful() && $root !== '' ? $root : null;
    }

    public function isClean(string $path): bool
    {
        $process = new Process(
            command: ['git', 'status', '--porcelain'],
            cwd: $path,
        );

        $process->run();

        if (!$process->isSuccessful()) {
            return false;
        }

        return trim($process->getOutput()) === '';
    }

    /**
     * List the changed and new files in a directory, relative to the repository root.
     *
     * @param list<string> $exclude Subdirectories to leave out, relative to $path
     * @return list<string>|null Null if git could not tell
     */
    public function changedFiles(string $path, array $exclude = []): ?array
    {
        $process = new Process(
            command: [
                'git', 'status', '--porcelain', '-z', '--untracked-files=all', '--no-renames', '--', '.',
                ...array_map(static fn (string $directory) => ':(exclude,literal)' . $directory, $exclude),
            ],
            cwd: $path,
        );

        $process->run();

        if (!$process->isSuccessful()) {
            return null;
        }

        // Each entry is a two-letter state, a space and the path
        return array_map(
            static fn (string $entry) => substr($entry, 3),
            array_values(array_filter(explode("\0", $process->getOutput()), static fn (string $entry) => $entry !== '')),
        );
    }

    /**
     * The repository's uncommitted files, relative to its root, as git status shows them.
     *
     * @return list<array{path: string, state: string}>|null State is changed, new, deleted or conflict. Null if git could not tell.
     */
    public function uncommittedFiles(string $path): ?array
    {
        // Every new file, not only the folder it is in
        $process = new Process(['git', 'status', '--porcelain', '-z', '--no-renames', '--untracked-files=all'], $path);
        $process->run();

        if (!$process->isSuccessful()) {
            return null;
        }

        $files = [];

        foreach (explode("\0", $process->getOutput()) as $entry) {
            if (strlen($entry) < 4) {
                continue;
            }

            // A two-letter state: the staged change, then the unstaged one
            $state   = substr($entry, 0, 2);
            $files[] = ['path' => substr($entry, 3), 'state' => match (true) {
                $state === '??'                                     => 'new',
                str_contains($state, 'U') || $state === 'AA'        => 'conflict',
                str_contains($state, 'D')                           => 'deleted',
                str_contains($state, 'A')                           => 'new',
                default                                             => 'changed',
            }];
        }

        return $files;
    }

    /**
     * When the last commit that changed these files, or anything in $path, was made.
     *
     * @param list<string> $files Relative to $path
     * @return string|null An ISO 8601 date, or null without such a commit
     */
    public function lastCommitDate(string $path, array $files = []): ?string
    {
        $process = new Process(['git', 'log', '-1', '--format=%cI', '--', ...($files ?: ['.'])], $path);
        $process->run();
        $date = trim($process->getOutput());

        return $process->isSuccessful() && $date !== '' ? $date : null;
    }


    /**
     * Orchard's update branches that are not in the checked-out branch yet.
     *
     * A branch counts once its lock files are, so an update that was squash-merged and pulled no longer counts.
     *
     * @return list<array{branch: string, date: string, pull_request: string|null}> Newest first
     */
    public function pendingUpdates(string $path, string $prefix): array
    {
        $process = new Process([
            'git', 'for-each-ref', '--no-merged=HEAD', '--sort=-committerdate',
            '--format=%(refname:short)%00%(committerdate:iso-strict)', 'refs/heads/' . rtrim($prefix, '-') . '-*',
        ], $path);
        $process->run();

        if (!$process->isSuccessful()) {
            return [];
        }

        $pending = [];

        foreach (array_filter(explode("\n", trim($process->getOutput()))) as $line) {
            [$branch, $date] = explode("\0", $line, 2) + [1 => ''];

            // Paths are relative to the project, which can be inside a larger repository
            $diff = new Process(['git', 'diff', '--quiet', 'HEAD', $branch, '--', 'composer.lock', 'package-lock.json'], $path);
            $diff->run();

            if ($diff->getExitCode() !== 1) {
                continue;
            }

            $config = new Process(['git', 'config', '--get', sprintf('branch.%s.%s', $branch, self::PULL_REQUEST_KEY)], $path);
            $config->run();
            $url = trim($config->getOutput());

            $pending[] = ['branch' => $branch, 'date' => $date, 'pull_request' => $url !== '' ? $url : null];
        }

        return $pending;
    }


    /**
     * The content of a file as it was committed last, or null if it was not.
     */
    public function committedFile(string $path, string $file): ?string
    {
        $process = new Process(['git', 'show', 'HEAD:./' . $file], $path);
        $process->run();

        return $process->isSuccessful() ? $process->getOutput() : null;
    }
}
