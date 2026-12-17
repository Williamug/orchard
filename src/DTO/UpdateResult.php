<?php

declare(strict_types=1);

namespace Orchard\DTO;

final readonly class UpdateResult
{
    /** Reason given for projects that a dry run would have updated */
    public const DRY_RUN = 'DRY_RUN';

    public function __construct(
        public Project $project,
        public UpdateStatus $status,
        public ?string $reason,
        public float $duration,
        public string $output,
        public string $errorOutput,
        /** Update branch the project was left on, if auto-branching was used */
        public ?string $branch = null,
        /** @var list<PackageChange> */
        public array $changes = [],
        /** @var list<string> Packages the update was limited to, empty for all */
        public array $packages = [],
        /** Problem that remains after a successful update */
        public ?string $warning = null,
        /** @var list<string> Files that Composer changed, relative to the repository root. Only known when committing. */
        public array $files = [],
        /** Short hash of the commit with the update */
        public ?string $commit = null,
        /** URL of the pull request with the update */
        public ?string $pullRequest = null,
        /** @var list<string> Committed files other than composer.lock, relative to the repository root */
        public array $otherFiles = [],
        /** Branch that a pull request is meant for, as named on the remote */
        public ?string $base = null,
        /** Where the update ran, if not in the project folder */
        public ?string $workingCopy = null,
        /** @var array{package: string, from: string, to: string, checks: list<string>}|null A constraint that was raised, by "orchard upgrade" */
        public ?array $upgrade = null,
        /** @var list<string> Packages without any allowed version that Composer would install, because all are vulnerable */
        public array $blocked = [],
        /** Whether Composer was told to install vulnerable versions, because there were no others */
        public bool $allowedVulnerable = false,
        /** @var array{before: int|null, after: int}|null Known vulnerabilities, if vulnerable versions were allowed */
        public ?array $vulnerabilities = null,
    ) {}

    /**
     * The directory where the update ran.
     */
    public function path(): string
    {
        return $this->workingCopy ?? $this->project->path;
    }

    /**
     * Copy the result with some properties replaced.
     */
    public function with(mixed ...$properties): self
    {
        return new self(...[...get_object_vars($this), ...$properties]);
    }

    /**
     * What went wrong. Composer reports most errors on stderr, but not all.
     */
    public function errorDetail(): string
    {
        if ($this->status !== UpdateStatus::FAILED) {
            return '';
        }

        return trim($this->errorOutput) !== '' ? trim($this->errorOutput) : trim($this->output);
    }

    public static function skipped(Project $project, string $reason): self
    {
        return new self(
            project: $project,
            status: UpdateStatus::SKIPPED,
            reason: $reason,
            duration: 0.0,
            output: '',
            errorOutput: '',
        );
    }

    /**
     * @param list<PackageChange> $changes
     */
    public static function success(
        Project $project,
        float $duration,
        string $output,
        ?string $branch = null,
        array $changes = [],
    ): self {
        return new self(
            project: $project,
            status: UpdateStatus::SUCCESS,
            reason: null,
            duration: $duration,
            output: $output,
            errorOutput: '',
            branch: $branch,
            changes: $changes,
        );
    }

    /**
     * @param list<PackageChange> $changes
     */
    public static function failed(
        Project $project,
        string $reason,
        float $duration = 0.0,
        string $output = '',
        string $errorOutput = '',
        ?string $branch = null,
        array $changes = [],
    ): self {
        return new self(
            project: $project,
            status: UpdateStatus::FAILED,
            reason: $reason,
            duration: $duration,
            output: $output,
            errorOutput: $errorOutput,
            branch: $branch,
            changes: $changes,
        );
    }

    public static function dryRun(Project $project): self
    {
        return new self(
            project: $project,
            status: UpdateStatus::SKIPPED,
            reason: self::DRY_RUN,
            duration: 0.0,
            output: '',
            errorOutput: '',
        );
    }
}
