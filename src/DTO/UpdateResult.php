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
    ) {}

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
