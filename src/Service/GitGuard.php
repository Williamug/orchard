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
}
