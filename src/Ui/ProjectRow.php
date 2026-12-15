<?php

declare(strict_types=1);

namespace Orchard\Ui;

use Orchard\DTO\AuditResult;
use Orchard\DTO\NpmAuditResult;
use Orchard\DTO\OutdatedResult;
use Orchard\DTO\Project;
use Orchard\DTO\UpdateResult;

/**
 * What is known about a project so far. Null means that a check has not finished.
 */
final class ProjectRow
{
    public ?OutdatedResult $outdated = null;
    public ?AuditResult $audit       = null;
    public ?NpmAuditResult $npm      = null;
    /** Whether npm checks the project too, so that $npm is expected */
    public bool $checksNpm           = false;
    public ?UpdateResult $update     = null;
    public bool $selected            = false;

    public function __construct(
        public Project $project,
    ) {}

    /**
     * Composer packages with known vulnerabilities, which a security update can fix.
     *
     * @return list<string>
     */
    public function vulnerablePackages(): array
    {
        return array_values(array_unique(array_column($this->audit?->findings ?? [], 'package')));
    }

    /**
     * Number of Composer and npm packages with known vulnerabilities.
     */
    public function vulnerableCount(): int
    {
        return count($this->vulnerablePackages())
            + count(array_unique(array_column($this->npm?->findings ?? [], 'package')));
    }

    /**
     * The worst severity of all known vulnerabilities, or null if there are none.
     */
    public function worstSeverity(): ?string
    {
        // Blocklists such as malware are not in the list, and worse than any severity
        $rank = static function (string $severity): int {
            $index = array_search($severity, ['critical', 'high', 'medium', 'low', 'unknown'], true);

            return $index === false ? -1 : $index;
        };

        $worst = null;

        // Findings are sorted, so the first of each is its worst
        foreach ([$this->audit?->findings[0] ?? null, $this->npm?->findings[0] ?? null] as $finding) {
            if ($finding !== null && ($worst === null || $rank($finding->severity) < $rank($worst))) {
                $worst = $finding->severity;
            }
        }

        return $worst;
    }
}
