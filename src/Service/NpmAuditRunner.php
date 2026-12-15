<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\NpmAuditResult;
use Orchard\DTO\Project;
use Orchard\DTO\SecurityFinding;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Checks JavaScript packages with "npm audit".
 *
 * Only package-lock.json is read, so node_modules is not needed. Yarn 1 has its own
 * audit command, but it relies on a service that npm has retired and finds nothing.
 */
class NpmAuditRunner
{
    private const COMMAND = ['npm', 'audit', '--package-lock-only', '--json'];

    private const LOCK_FILE = 'package-lock.json';

    /** Lock files of other package managers, which npm cannot read */
    private const OTHER_LOCK_FILES = ['yarn.lock', 'pnpm-lock.yaml', 'bun.lock', 'bun.lockb'];

    /** npm's severities, in Composer's words */
    private const SEVERITIES = ['critical' => 'critical', 'high' => 'high', 'moderate' => 'medium', 'low' => 'low', 'info' => 'low'];

    private const ORDER = ['critical', 'high', 'medium', 'low', 'unknown'];

    public function isAvailable(): bool
    {
        return (new ExecutableFinder())->find('npm') !== null;
    }

    /**
     * Whether the project has JavaScript packages at all.
     */
    public function applies(Project $project): bool
    {
        return is_file($project->path . '/package.json');
    }

    /**
     * @param int $timeout Seconds, or 0 for no limit
     */
    public function check(Project $project, int $timeout = 0): NpmAuditResult
    {
        $skipped = $this->skipped($project);

        if ($skipped !== null) {
            return $skipped;
        }

        $process = $this->createProcess($project, $timeout);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return $this->read($project, $process, timedOut: true);
        }

        return $this->read($project, $process);
    }

    /**
     * The result for a project that npm cannot check, or null if it can.
     */
    public function skipped(Project $project): ?NpmAuditResult
    {
        if (is_file($project->path . '/' . self::LOCK_FILE)) {
            return null;
        }

        foreach (self::OTHER_LOCK_FILES as $file) {
            if (is_file($project->path . '/' . $file)) {
                return new NpmAuditResult($project, notChecked: sprintf('not checked, because it uses %s. Only npm is supported.', $file));
            }
        }

        return new NpmAuditResult($project, notChecked: sprintf('not checked, because there is no %s', self::LOCK_FILE));
    }

    /**
     * Build the process without starting it, so the caller controls scheduling.
     */
    public function createProcess(Project $project, int $timeout = 0): Process
    {
        return new Process(self::COMMAND, $project->path, timeout: $timeout > 0 ? $timeout : null);
    }

    /**
     * Turn a finished process into a result.
     */
    public function read(Project $project, Process $process, bool $timedOut = false): NpmAuditResult
    {
        if ($timedOut) {
            return new NpmAuditResult($project, error: sprintf('Timed out after %ds', (int) $process->getTimeout()));
        }

        return $this->parse($project, $process->getOutput(), $process->getErrorOutput());
    }

    /**
     * npm exits with 1 when it finds something, so the output tells whether the check worked.
     */
    private function parse(Project $project, string $output, string $errorOutput): NpmAuditResult
    {
        $data = json_decode($output, true);

        if (is_array($data) && isset($data['error'])) {
            $error = $data['error'];

            return new NpmAuditResult($project, error: is_array($error)
                ? trim(($error['summary'] ?? '') . "\n" . ($error['detail'] ?? '')) ?: 'npm could not check the project.'
                : (string) $error);
        }

        if (!is_array($data) || !isset($data['vulnerabilities']) || !is_array($data['vulnerabilities'])) {
            return new NpmAuditResult($project, error: trim($errorOutput) ?: 'npm returned an unexpected response.');
        }

        return new NpmAuditResult($project, $this->findings($data['vulnerabilities'], $this->versions($project)));
    }

    /**
     * @param array<string, mixed>  $vulnerabilities
     * @param array<string, string> $versions
     * @return list<SecurityFinding>
     */
    private function findings(array $vulnerabilities, array $versions): array
    {
        $findings = [];

        foreach ($vulnerabilities as $name => $vulnerability) {
            // Entries that are only affected through another package name it as a string
            foreach ($vulnerability['via'] ?? [] as $via) {
                if (!is_array($via) || !isset($via['title'])) {
                    continue;
                }

                $package = (string) ($via['name'] ?? $name);
                $link    = isset($via['url']) ? (string) $via['url'] : null;

                $findings[$package . ' ' . ($link ?? $via['title'])] = new SecurityFinding(
                    $package,
                    $versions[$package] ?? null,
                    self::SEVERITIES[$via['severity'] ?? ''] ?? 'unknown',
                    (string) $via['title'],
                    $link !== null && preg_match('~/(GHSA-[\w-]+)$~', $link, $match) === 1 ? $match[1] : null,
                    isset($via['range']) ? (string) $via['range'] : null,
                    $link,
                );
            }
        }

        $findings = array_values($findings);

        usort($findings, static fn (SecurityFinding $a, SecurityFinding $b) =>
            [array_search($a->severity, self::ORDER, true), $a->package]
            <=> [array_search($b->severity, self::ORDER, true), $b->package]);

        return $findings;
    }

    /**
     * Versions of the packages at the top of node_modules, as package-lock.json records them.
     *
     * @return array<string, string>
     */
    private function versions(Project $project): array
    {
        $lock     = json_decode((string) @file_get_contents($project->path . '/' . self::LOCK_FILE), true);
        $versions = [];

        foreach (is_array($lock) ? $lock['packages'] ?? [] : [] as $path => $package) {
            if (is_string($path) && preg_match('~^node_modules/((?:@[^/]+/)?[^/]+)$~', $path, $match) === 1 && isset($package['version'])) {
                $versions[$match[1]] = (string) $package['version'];
            }
        }

        return $versions;
    }
}
