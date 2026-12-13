<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\OutdatedResult;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class OutdatedRunner
{
    private const COMPOSER_COMMAND = [
        'composer', 'outdated', '--direct', '--format=json', '--no-interaction',
    ];

    /**
     * @param int $timeout Seconds, or 0 for no limit
     */
    public function check(string $projectName, string $projectPath, int $timeout = 0): OutdatedResult
    {
        $process = new Process(
            command: self::COMPOSER_COMMAND,
            cwd: $projectPath,
            timeout: $timeout > 0 ? $timeout : null,
        );

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return OutdatedResult::failed($projectName, $projectPath, sprintf('Timed out after %ds', $timeout));
        }

        $data = json_decode($process->getOutput(), true);

        // The "installed" key is present even when nothing is outdated
        if (isset($data['installed'])) {
            return OutdatedResult::success($projectName, $projectPath, $data['installed']);
        }

        // Composer answers with an empty list, and no error, when nothing is installed
        if ($data === [] && $process->isSuccessful()) {
            return OutdatedResult::failed($projectName, $projectPath, 'Dependencies are not installed. Run "composer install" first.');
        }

        return OutdatedResult::failed(
            $projectName,
            $projectPath,
            trim($process->getErrorOutput()) ?: 'Composer returned an unexpected response.',
        );
    }
}
