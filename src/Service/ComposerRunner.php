<?php

declare(strict_types=1);

namespace Orchard\Service;

use Symfony\Component\Process\Process;

class ComposerRunner
{
    // Output is only captured for error reports, so colours and progress bars are noise
    private const UPDATE_COMMAND = [
        'composer', 'update', '--with-all-dependencies', '--no-interaction', '--no-ansi', '--no-progress',
    ];

    /**
     * Build the update process without starting it, so the caller controls scheduling.
     *
     * @param int          $timeout  Seconds, or 0 for no limit
     * @param list<string> $packages Packages to update, or none for all
     * @param array<string, string> $environment Settings for Composer
     */
    public function createUpdateProcess(string $path, int $timeout = 0, array $packages = [], array $environment = []): Process
    {
        return new Process(
            command: [...self::UPDATE_COMMAND, ...$packages],
            cwd: $path,
            // Leaves shared dependencies alone where possible. Composer before 2.7 ignores it.
            env: $environment + ($packages !== [] ? ['COMPOSER_MINIMAL_CHANGES' => '1'] : []),
            timeout: $timeout > 0 ? $timeout : null,
        );
    }

    /**
     * Raise a package's constraint in composer.json, and update it and what depends on it.
     *
     * @param int $timeout Seconds, or 0 for no limit
     */
    public function createRequireProcess(string $path, string $package, string $constraint, bool $dev = false, int $timeout = 0): Process
    {
        return new Process(
            // Without --dev, Composer would move a development package to "require"
            command: ['composer', 'require', $package . ':' . $constraint, ...($dev ? ['--dev'] : []), '--with-all-dependencies', '--no-interaction', '--no-ansi', '--no-progress'],
            cwd: $path,
            timeout: $timeout > 0 ? $timeout : null,
        );
    }

    public function getVersion(string $path): ?string
    {
        $process = new Process(
            command: ['composer', '--version', '--no-ansi'],
            cwd: $path,
        );

        $process->run();

        if (!$process->isSuccessful()) {
            return null;
        }

        $output = trim($process->getOutput());

        if (preg_match('/Composer version (\S+)/', $output, $matches)) {
            return $matches[1];
        }

        return null;
    }
}
