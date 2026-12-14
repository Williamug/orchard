<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\AuditResult;
use Orchard\DTO\Project;
use Orchard\DTO\SecurityFinding;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class AuditRunner
{
    // The lock file is enough, so projects don't need their dependencies installed
    private const COMPOSER_COMMAND = ['composer', 'audit', '--locked', '--format=json', '--no-interaction'];

    private const SEVERITIES = ['critical', 'high', 'medium', 'low', 'unknown'];

    public function __construct(
        private readonly LockFileComparer $lockFiles,
    ) {}

    /**
     * @param int $timeout Seconds, or 0 for no limit
     */
    public function check(Project $project, int $timeout = 0): AuditResult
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
    public function read(Project $project, Process $process, bool $timedOut = false): AuditResult
    {
        if (!is_file($project->path . '/composer.lock')) {
            return new AuditResult($project, error: 'There is no composer.lock. Run "composer update" to create it.');
        }

        if ($timedOut) {
            return new AuditResult($project, error: sprintf('Timed out after %ds', (int) $process->getTimeout()));
        }

        // The exit code can't tell vulnerable projects from failed checks, but the output can
        $data = json_decode($process->getOutput(), true);

        if (!isset($data['advisories']) && !isset($data['filter'])) {
            return new AuditResult(
                $project,
                error: trim($process->getErrorOutput()) ?: 'Composer returned an unexpected response.',
            );
        }

        return new AuditResult(
            $project,
            $this->findings($data, $this->lockFiles->snapshot($project->path)),
            $data['abandoned'] ?? [],
        );
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $versions
     * @return list<SecurityFinding>
     */
    private function findings(array $data, array $versions): array
    {
        $findings = [];

        // Packages on a blocklist, which is how Composer reports known malware
        foreach ($data['filter'] ?? [] as $package => $entries) {
            foreach ($entries as $entry) {
                $findings[] = new SecurityFinding(
                    $package,
                    $versions[$package] ?? null,
                    $entry['listName'],
                    $entry['reason'] ?? sprintf('Listed as %s', $entry['listName']),
                    $entry['id'] ?? null,
                    $entry['constraint'] ?? null,
                    $entry['url'] ?? null,
                );
            }
        }

        foreach ($data['advisories'] ?? [] as $package => $advisories) {
            foreach ($advisories as $advisory) {
                $severity   = $advisory['severity'] ?? 'unknown';
                $findings[] = new SecurityFinding(
                    $package,
                    $versions[$package] ?? null,
                    in_array($severity, self::SEVERITIES, true) ? $severity : 'unknown',
                    $advisory['title'],
                    $advisory['cve'] ?? $advisory['advisoryId'] ?? null,
                    $advisory['affectedVersions'] ?? null,
                    $advisory['link'] ?? null,
                );
            }
        }

        // Blocklists are not a severity, so array_search returns false and they sort first
        usort($findings, static fn (SecurityFinding $a, SecurityFinding $b) =>
            [(int) array_search($a->severity, ['', ...self::SEVERITIES], true), $a->package]
            <=> [(int) array_search($b->severity, ['', ...self::SEVERITIES], true), $b->package]);

        return $findings;
    }
}
