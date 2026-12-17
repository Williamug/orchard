<?php

declare(strict_types=1);

namespace Orchard\DTO;

/**
 * Validated settings. The property defaults are Orchard's built-in defaults.
 */
final readonly class Config
{
    public function __construct(
        /** @var list<string> Directories to scan, or none for the current directory */
        public array $basePaths = [],
        public int $parallel = 2,
        public bool $recursive = false,
        /** @var list<string> */
        public array $exclude = [],
        /** Seconds allowed per Composer process or check, 0 for no limit */
        public int $timeout = 0,
        public bool $autoBranch = false,
        public string $branchPrefix = 'chore/orchard-update',
        /** @var list<string> Shell commands to run in each updated project */
        public array $checks = [],
        /** Also update JavaScript packages with npm */
        public bool $npm = false,
    ) {}

    /**
     * @param list<string> $paths
     */
    public function withBasePaths(array $paths): self
    {
        return new self(...['basePaths' => $paths] + get_object_vars($this));
    }

    /**
     * Name of today's update branch.
     */
    public function updateBranch(?string $prefix = null): string
    {
        return sprintf('%s-%s', rtrim($prefix ?? $this->branchPrefix, '-'), date('Y-m-d'));
    }
}
