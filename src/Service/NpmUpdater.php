<?php

declare(strict_types=1);

namespace Orchard\Service;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Updates JavaScript packages with npm, within the versions that package.json allows.
 */
class NpmUpdater
{
    /** Only known vulnerabilities. Never --force, which can install breaking versions. */
    public const FIX = 'fix';
    /** All packages */
    public const UPDATE = 'update';

    private const COMMANDS = [
        self::FIX    => ['npm', 'audit', 'fix', '--no-fund', '--no-progress', '--color=false'],
        self::UPDATE => ['npm', 'update', '--no-fund', '--no-audit', '--no-progress', '--color=false'],
    ];

    public function isAvailable(): bool
    {
        return (new ExecutableFinder())->find('npm') !== null;
    }

    /**
     * Whether npm manages the project's JavaScript packages. Projects that use Yarn, pnpm or Bun have no package-lock.json.
     */
    public function applies(string $path): bool
    {
        return is_file($path . '/package.json') && is_file($path . '/package-lock.json');
    }

    /**
     * The command, for example to show what is running.
     */
    public static function command(string $mode): string
    {
        return implode(' ', array_slice(self::COMMANDS[$mode], 0, $mode === self::FIX ? 3 : 2));
    }

    /**
     * Build the process without starting it, so the caller controls scheduling.
     *
     * @param int $timeout Seconds, or 0 for no limit
     */
    public function createProcess(string $path, string $mode, int $timeout = 0): Process
    {
        return new Process(self::COMMANDS[$mode], $path, timeout: $timeout > 0 ? $timeout : null);
    }

    /**
     * The files that npm writes, to put back if it fails.
     *
     * @return array<string, string|null> Contents by file name, null for a missing file
     */
    public function saveFiles(string $path): array
    {
        $files = [];

        foreach (['package.json', 'package-lock.json'] as $file) {
            $files[$file] = is_file($path . '/' . $file) ? (string) file_get_contents($path . '/' . $file) : null;
        }

        return $files;
    }

    /**
     * @param array<string, string|null> $files From saveFiles()
     */
    public function restoreFiles(string $path, array $files): void
    {
        foreach ($files as $file => $contents) {
            if ($contents !== null) {
                file_put_contents($path . '/' . $file, $contents);
            }
        }
    }

    /**
     * npm's first error message, such as "code ERESOLVE", or null.
     */
    public static function firstError(string $errorOutput): ?string
    {
        return preg_match('/^npm (?:error|ERR!) (.+)$/m', $errorOutput, $match) === 1 ? trim($match[1]) : null;
    }

    /**
     * What a finished process means.
     *
     * "npm audit fix" exits with 1 when it fixed what it could, but some vulnerabilities need breaking changes.
     * It then ends with a count such as "35 vulnerabilities (7 low, 28 high)" or "1 high severity vulnerability".
     *
     * @return array{failure: string|null, warning: string|null}
     */
    public function outcome(Process $process, string $mode): array
    {
        if ($process->isSuccessful()) {
            return ['failure' => null, 'warning' => null];
        }

        $isError = preg_match('/^npm (error|ERR!)/m', $process->getErrorOutput()) === 1;

        if ($mode === self::FIX && !$isError && preg_match('/^(\d+) (?:\w+ severity )?vulnerabilit(?:y|ies)\b/m', $process->getOutput(), $match)) {
            return ['failure' => null, 'warning' => sprintf(
                'npm could not fix %d %s without breaking changes. Run "npm audit" in the project to see them.',
                $match[1],
                $match[1] === '1' ? 'vulnerability' : 'vulnerabilities',
            )];
        }

        return ['failure' => sprintf('npm exited with code %d', $process->getExitCode() ?? 1), 'warning' => null];
    }
}
