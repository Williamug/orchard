<?php

declare(strict_types=1);

namespace Orchard\DTO;

/**
 * Known vulnerabilities in a project's JavaScript packages, found with npm.
 */
final readonly class NpmAuditResult
{
    public function __construct(
        public Project $project,
        /** @var list<SecurityFinding> Most severe first */
        public array $findings = [],
        /** Why the project could not be checked, or null if it was */
        public ?string $error = null,
        /** Why the project was not checked, for example because it uses Yarn */
        public ?string $notChecked = null,
    ) {}

    /**
     * Whether nothing is known to be wrong. Projects that were not checked count as passed,
     * because a computer or project without npm is not an error.
     */
    public function passed(): bool
    {
        return $this->error === null && $this->findings === [];
    }

    public function checked(): bool
    {
        return $this->notChecked === null;
    }
}
