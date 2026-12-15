<?php

declare(strict_types=1);

namespace Orchard\Service;

use Symfony\Component\Process\Process;

class GitGuard
{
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

}
