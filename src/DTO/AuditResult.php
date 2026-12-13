<?php

declare(strict_types=1);

namespace Orchard\DTO;

final readonly class AuditResult
{
    public function __construct(
        public Project $project,
        /** @var list<SecurityFinding> Most severe first */
        public array $findings = [],
        /** @var array<string, string|null> Suggested replacements by abandoned package */
        public array $abandoned = [],
        /** Why the project could not be checked, or null if it was */
        public ?string $error = null,
    ) {}

    public function passed(): bool
    {
        return $this->error === null && $this->findings === [];
    }
}
