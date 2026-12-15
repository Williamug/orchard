<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\Project;
use Orchard\DTO\UpdateResult;

/**
 * Decides which packages of a project a targeted update is limited to.
 */
class UpdatePlanner
{
    private const SKIP_REASON_NOT_INSTALLED  = 'NOT_INSTALLED';
    private const SKIP_REASON_NOT_VULNERABLE = 'NOT_VULNERABLE';
    private const FAIL_REASON_AUDIT          = 'AUDIT_FAILED';

    public function __construct(
        private readonly LockFileComparer $lockFiles,
        private readonly AuditRunner $auditRunner,
    ) {}

    /**
     * Find the requested packages. Composer reports success for packages that are
     * not installed, so projects without any of them must be left out here.
     *
     * @param list<string> $patterns Package names, where * matches anything
     * @return list<string>|UpdateResult The packages, or the result if there is nothing to update
     */
    public function matching(Project $project, array $patterns): array|UpdateResult
    {
        $regexes  = array_map(
            static fn (string $pattern) => '~^' . str_replace('\*', '.*', preg_quote($pattern, '~')) . '$~i',
            $patterns,
        );
        $packages = array_values(array_filter(
            array_keys($this->lockFiles->snapshot($project->path)),
            static function (string $name) use ($regexes): bool {
                foreach ($regexes as $regex) {
                    if (preg_match($regex, $name) === 1) {
                        return true;
                    }
                }

                return false;
            },
        ));

        return $packages !== [] ? $packages : UpdateResult::skipped($project, self::SKIP_REASON_NOT_INSTALLED);
    }

    /**
     * @param int $timeout Seconds, or 0 for no limit
     * @return list<string>|UpdateResult The packages, or the result if there is nothing to update
     */
    public function vulnerable(Project $project, int $timeout): array|UpdateResult
    {
        $audit = $this->auditRunner->check($project, $timeout);

        if ($audit->error !== null) {
            return UpdateResult::failed($project, self::FAIL_REASON_AUDIT, errorOutput: $audit->error);
        }

        $packages = array_values(array_unique(array_column($audit->findings, 'package')));

        return $packages !== [] ? $packages : UpdateResult::skipped($project, self::SKIP_REASON_NOT_VULNERABLE);
    }

    /**
     * Check a security update again. Composer succeeds even if a project's version
     * constraints rule out the fixed versions.
     */
    public function verify(UpdateResult $result, int $timeout): UpdateResult
    {
        // A pull request's update ran in a separate copy
        $project = $result->workingCopy === null ? $result->project : new Project(
            $result->project->name,
            $result->workingCopy,
            $result->project->laravelVersion,
            $result->project->phpConstraint,
            $result->project->isGitRepo,
            $result->project->isGitClean,
        );
        $audit   = $this->auditRunner->check($project, $timeout);

        if ($audit->passed()) {
            return $result;
        }

        $warning = $audit->error !== null
            ? 'Could not check for remaining vulnerabilities: ' . $audit->error
            : 'Still vulnerable: ' . implode(', ', array_unique(array_column($audit->findings, 'package')));

        // Keeps a warning from npm
        return $result->with(warning: $result->warning !== null ? $result->warning . "\n" . $warning : $warning);
    }
}
