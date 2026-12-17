<?php

declare(strict_types=1);

namespace Orchard\Ui;

use Orchard\DTO\SupportStatus;

/**
 * Which projects the list shows: the same choices as in the browser dashboard.
 */
enum ProjectFilter: string
{
    case ALL         = 'All projects';
    case VULNERABLE  = 'Vulnerable';
    case OUTDATED    = 'Outdated';
    case UNCOMMITTED = 'Uncommitted changes';
    case PENDING     = 'Update waiting to be merged';
    case UNSUPPORTED = 'Laravel or PHP without security fixes';
    case UNKNOWN     = 'Could not be checked';

    public function matches(ProjectRow $row): bool
    {
        $project = $row->project;

        return match ($this) {
            self::ALL         => true,
            self::VULNERABLE  => $row->vulnerableCount() > 0,
            self::OUTDATED    => ($row->outdated?->packages ?? []) !== [],
            self::UNCOMMITTED => $project->isGitRepo && !$project->isGitClean,
            self::PENDING     => $project->pendingUpdates !== [],
            self::UNSUPPORTED => array_filter(
                [$project->laravelSupport, $project->phpSupport],
                static fn (?SupportStatus $support) => $support?->needsAttention() === true,
            ) !== [],
            self::UNKNOWN     => $row->audit?->error !== null || $row->npm?->error !== null || $row->outdated?->failed === true,
        };
    }
}
