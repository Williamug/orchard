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

    public function __construct(
        private readonly int $timeout = 0,
    ) {}

    /**
     * Build the update process without starting it, so the caller controls scheduling.
     */
    public function createUpdateProcess(string $path): Process
    {
        return new Process(
            command: self::UPDATE_COMMAND,
            cwd: $path,
            timeout: $this->timeout > 0 ? $this->timeout : null,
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
