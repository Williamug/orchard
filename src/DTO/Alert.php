<?php

declare(strict_types=1);

namespace Orchard\DTO;

/**
 * Problems in one project that the last check did not know about.
 */
final readonly class Alert
{
    /**
     * @param list<string> $problems Such as "critical vulnerability in laravel/framework"
     * @param string|null  $severity The most severe new vulnerability, or null if there is none
     */
    public function __construct(
        public string $project,
        public string $path,
        public array $problems,
        public ?string $severity = null,
    ) {}

    /**
     * For example "billing-api: critical vulnerability in laravel/framework, and 2 more".
     */
    public function summary(): string
    {
        $more = count($this->problems) - 1;

        return sprintf('%s: %s%s', $this->project, $this->problems[0], $more > 0 ? sprintf(', and %d more', $more) : '');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['project' => $this->project, 'path' => $this->path, 'severity' => $this->severity, 'problems' => $this->problems];
    }
}
