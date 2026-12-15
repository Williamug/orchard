<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\Alert;
use Orchard\DTO\AuditResult;
use Orchard\DTO\NpmAuditResult;
use Orchard\DTO\Project;
use Orchard\DTO\SupportState;

/**
 * Finds what is new since the last check: vulnerabilities, and Laravel or PHP versions losing their security fixes.
 *
 * The state of a check is a list of problems per project, each under a key that stays the same from one check to
 * the next, so that a problem is reported once, when it first appears.
 */
final class AlertDetector
{
    private const SEVERITIES = ['critical', 'high', 'medium', 'low', 'unknown'];

    /**
     * The problems of each project as they stand.
     *
     * @param list<Project>               $projects
     * @param array<int, AuditResult>     $audits   By the project's index
     * @param array<int, NpmAuditResult>  $npm      By the project's index
     * @param array<string, mixed>|null   $previous The last check's state, to keep what could not be checked this time
     * @return array<string, array{name: string, problems: array<string, array{text: string, severity: string|null}>}> By path
     */
    public function state(array $projects, array $audits, array $npm, ?array $previous = null): array
    {
        $state = [];

        foreach ($projects as $index => $project) {
            $problems = [];
            $old      = $previous['projects'][$project->path]['problems'] ?? [];

            foreach ([['composer', $audits[$index] ?? null], ['npm', $npm[$index] ?? null]] as [$manager, $result]) {
                if ($result === null || ($result instanceof NpmAuditResult && !$result->checked())) {
                    continue;
                }

                if ($result->error !== null) {
                    // Not checked this time, so neither new nor fixed
                    $problems += array_filter($old, static fn (string $key) => str_starts_with($key, $manager . ':'), ARRAY_FILTER_USE_KEY);
                    continue;
                }

                foreach ($result->findings as $finding) {
                    $key = sprintf('%s:%s:%s', $manager, $finding->package, $finding->id ?? $finding->title);
                    $problems[$key] = [
                        'text'     => sprintf('%s vulnerability in %s%s', $finding->severity, $finding->package, $manager === 'npm' ? ' (npm)' : ''),
                        'severity' => $finding->severity,
                    ];
                }
            }

            foreach ([$project->laravelSupport, $project->phpSupport] as $support) {
                if ($support === null || !$support->needsAttention()) {
                    continue;
                }

                $ended = $support->state === SupportState::ENDED;
                $key   = sprintf('support:%s:%s:%s', strtolower($support->product), $support->version, $ended ? 'ended' : 'soon');
                $problems[$key] = [
                    'text'     => sprintf('%s %s: %s', $support->product, $support->version, $support->describe()),
                    'severity' => null,
                ];
            }

            $state[$project->path] = ['name' => $project->name, 'problems' => $problems];
        }

        return $state;
    }

    /**
     * What is in the current state but was not in the previous one.
     *
     * @param array<string, array{name: string, problems: array<string, array{text: string, severity: string|null}>}> $current
     * @param array<string, mixed> $previous
     * @return list<Alert> Most severe first
     */
    public function compare(array $current, array $previous): array
    {
        $alerts = [];

        foreach ($current as $path => $project) {
            $new = array_diff_key($project['problems'], $previous['projects'][$path]['problems'] ?? []);

            if ($new === []) {
                continue;
            }

            uasort($new, fn (array $a, array $b) => $this->rank($a['severity']) <=> $this->rank($b['severity']));
            $first = reset($new);

            $alerts[] = new Alert($project['name'], $path, array_values(array_column($new, 'text')), $first['severity']);
        }

        usort($alerts, fn (Alert $a, Alert $b) => $this->rank($a->severity) <=> $this->rank($b->severity) ?: strcasecmp($a->project, $b->project));

        return $alerts;
    }

    /**
     * Malware and other blocklists rank first, problems without a severity last.
     */
    private function rank(?string $severity): int
    {
        if ($severity === null) {
            return count(self::SEVERITIES);
        }

        $index = array_search($severity, self::SEVERITIES, true);

        return $index === false ? -1 : $index;
    }
}
