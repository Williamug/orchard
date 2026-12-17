<?php

declare(strict_types=1);

namespace Orchard\Ui;

use Orchard\DTO\SecurityFinding;

/**
 * Which vulnerabilities a project's page shows.
 */
final class FindingFilter
{
    private const SEVERITIES = ['critical', 'high', 'medium', 'low', 'unknown'];

    public string $search    = '';
    public ?string $severity = null;
    public ?string $package  = null;

    public function isActive(): bool
    {
        return trim($this->search) !== '' || $this->severity !== null || $this->package !== null;
    }

    public function matches(SecurityFinding $finding): bool
    {
        if (($this->severity !== null && $finding->severity !== $this->severity)
            || ($this->package !== null && $finding->package !== $this->package)) {
            return false;
        }

        $text = implode(' ', [$finding->severity, $finding->package, $finding->version, $finding->title, $finding->id]);

        // Every word has to be there, in any order
        foreach (preg_split('/\s+/', $this->search, flags: PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (mb_stripos($text, $word) === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<SecurityFinding> $findings What there is to choose from
     */
    public function nextSeverity(array $findings, int $step): void
    {
        $found = array_unique(array_column($findings, 'severity'));
        // Blocklists such as malware are not a severity, and come first
        usort($found, static fn (string $a, string $b) => self::rank($a) <=> self::rank($b));

        $this->severity = self::next($found, $this->severity, $step);
    }

    /**
     * @param list<SecurityFinding> $findings What there is to choose from
     */
    public function nextPackage(array $findings, int $step): void
    {
        $found = array_unique(array_column($findings, 'package'));
        sort($found);

        $this->package = self::next($found, $this->package, $step);
    }

    private static function rank(string $severity): int
    {
        $index = array_search($severity, self::SEVERITIES, true);

        return $index === false ? -1 : $index;
    }

    /**
     * @param list<string> $values
     */
    private static function next(array $values, ?string $current, int $step): ?string
    {
        // Null, for all of them, is one of the choices
        $choices = [null, ...$values];
        $index   = array_search($current, $choices, true);

        return $choices[((int) $index + $step + count($choices)) % count($choices)];
    }
}
