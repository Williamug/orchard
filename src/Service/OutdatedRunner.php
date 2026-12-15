<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\OutdatedResult;
use Orchard\DTO\Project;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class OutdatedRunner
{
    // The lock file is enough, so projects don't need their dependencies installed.
    // It is also what the project actually uses, even if vendor holds other versions.
    private const COMPOSER_COMMAND = [
        'composer', 'outdated', '--direct', '--locked', '--format=json', '--no-interaction',
    ];

    /**
     * @param int $timeout Seconds, or 0 for no limit
     */
    public function check(Project $project, int $timeout = 0): OutdatedResult
    {
        $process = $this->createProcess($project, $timeout);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return $this->read($project, $process, timedOut: true);
        }

        return $this->read($project, $process);
    }

    /**
     * Build the process without starting it, so the caller controls scheduling.
     */
    public function createProcess(Project $project, int $timeout = 0): Process
    {
        return new Process(
            command: self::COMPOSER_COMMAND,
            cwd: $project->path,
            timeout: $timeout > 0 ? $timeout : null,
        );
    }

    /**
     * Turn a finished process into a result.
     */
    public function read(Project $project, Process $process, bool $timedOut = false): OutdatedResult
    {
        [$projectName, $projectPath] = [$project->name, $project->path];

        if ($timedOut) {
            return OutdatedResult::failed($projectName, $projectPath, sprintf('Timed out after %ds', (int) $process->getTimeout()));
        }

        $data = json_decode($process->getOutput(), true);

        // The "locked" key is present even when nothing is outdated
        if (is_array($data) && isset($data['locked']) && is_array($data['locked'])) {
            return OutdatedResult::success($projectName, $projectPath, $data['locked']);
        }

        // Composer's own message ends with a long list of its options
        if (!is_file($projectPath . DIRECTORY_SEPARATOR . 'composer.lock')) {
            return OutdatedResult::failed($projectName, $projectPath, 'There is no composer.lock. Run "composer update" first.');
        }

        return OutdatedResult::failed(
            $projectName,
            $projectPath,
            trim($process->getErrorOutput()) ?: 'Composer returned an unexpected response.',
        );
    }
}
