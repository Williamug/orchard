<?php

declare(strict_types=1);

namespace Orchard\Ui;

use Orchard\DTO\AuditResult;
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
    public ?UpdateResult $update     = null;
    public bool $selected            = false;

    public function __construct(
        public Project $project,
    ) {}

    /**
     * @return list<string>
     */
    public function vulnerablePackages(): array
    {
        return array_values(array_unique(array_column($this->audit?->findings ?? [], 'package')));
    }
}
