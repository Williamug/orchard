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
        private readonly GitGuard $gitGuard = new GitGuard(),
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
        $audit = $this->auditRunner->check($this->at($result->project, $result->path()), $timeout);

        if ($audit->passed()) {
            return $result;
        }

        $warning = $audit->error !== null
            ? 'Could not check for remaining vulnerabilities: ' . $audit->error
            : 'Still vulnerable: ' . implode(', ', array_unique(array_column($audit->findings, 'package')));

        if ($result->blocked !== [] && !$result->allowedVulnerable && $audit->error === null) {
            $warning .= "\n" . 'composer.json allows no version without known vulnerabilities of ' . implode(', ', $result->blocked)
                . '. The real fix is a newer major version. Until then, --allow-vulnerable installs the newest one it allows.';
        }

        // Keeps a warning from npm
        return $result->with(warning: $result->warning !== null ? $result->warning . "\n" . $warning : $warning);
    }

    /**
     * Count the known vulnerabilities before and after an update that has not been committed yet.
     */
    public function compare(UpdateResult $result, int $timeout): UpdateResult
    {
        $after = $this->auditRunner->check($this->at($result->project, $result->path()), $timeout);

        return $after->error !== null ? $result : $result->with(vulnerabilities: [
            'before' => $this->countCommitted($result, $timeout),
            'after'  => count($after->findings),
        ]);
    }

    private function countCommitted(UpdateResult $result, int $timeout): ?int
    {
        $files = [
            'composer.json' => $this->gitGuard->committedFile($result->path(), 'composer.json'),
            'composer.lock' => $this->gitGuard->committedFile($result->path(), 'composer.lock'),
        ];
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'orchard-audit-' . bin2hex(random_bytes(6));

        if (in_array(null, $files, true) || !@mkdir($directory, 0700)) {
            return null;
        }

        try {
            foreach ($files as $name => $content) {
                file_put_contents($directory . DIRECTORY_SEPARATOR . $name, $content);
            }

            $before = $this->auditRunner->check($this->at($result->project, $directory), $timeout);

            return $before->error === null ? count($before->findings) : null;
        } finally {
            array_map(static fn (string $name) => @unlink($directory . DIRECTORY_SEPARATOR . $name), array_keys($files));
            @rmdir($directory);
        }
    }

    /**
     * The same project in another directory.
     */
    private function at(Project $project, string $path): Project
    {
        return $path === $project->path ? $project : new Project(
            $project->name,
            $path,
            $project->laravelVersion,
            $project->phpConstraint,
            $project->isGitRepo,
            $project->isGitClean,
        );
    }
}
