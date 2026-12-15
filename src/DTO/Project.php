<?php

declare(strict_types=1);

namespace Orchard\DTO;

final readonly class Project
{
    public function __construct(
        public string $name,
        public string $path,
        public ?string $laravelVersion,
        public ?string $phpConstraint,
        public bool $isGitRepo,
        public bool $isGitClean,
        public ?SupportStatus $laravelSupport = null,
        public ?SupportStatus $phpSupport = null,
    ) {}

    /**
     * Laravel and PHP versions without security fixes, now or soon.
     *
     * @return list<SupportStatus>
     */
    public function supportWarnings(): array
    {
        return array_values(array_filter(
            [$this->laravelSupport, $this->phpSupport],
            static fn (?SupportStatus $status) => $status?->needsAttention() ?? false,
        ));
    }

    public function gitStatus(): string
    {
        if (!$this->isGitRepo) {
            return 'NOT_GIT_REPO';
        }

        return $this->isGitClean ? 'clean' : 'dirty';
    }
}
