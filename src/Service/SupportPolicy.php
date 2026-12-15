<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\SupportState;
use Orchard\DTO\SupportStatus;

/**
 * Tells whether versions of Laravel and PHP still get fixes, from dates that ship with Orchard.
 */
class SupportPolicy
{
    public const PLATFORM = 'config.platform.php';
    public const LOWEST   = 'lowest version allowed';

    /** @var array{laravel: array<string, array<string, string|null>>, php: array<string, array<string, string|null>>} */
    private array $data;

    private string $today;

    /**
     * @param string|null $file  The dates, by default the ones that ship with Orchard
     * @param string|null $today Y-m-d, for tests
     */
    public function __construct(?string $file = null, ?string $today = null)
    {
        $this->data  = json_decode((string) file_get_contents($file ?? __DIR__ . '/../Resources/support.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->today = $today ?? date('Y-m-d');
    }

    /**
     * @param string|null $version An installed version, such as v12.67.0
     */
    public function laravel(?string $version): ?SupportStatus
    {
        if ($version === null || !preg_match('/^v?(\d+)\.(\d+)/', $version, $match)) {
            return null;
        }

        // Laravel 5 had a release cycle for each minor version
        $cycle = (int) $match[1] >= 6 ? $match[1] : $match[1] . '.' . $match[2];

        return $this->status('Laravel', 'laravel', $cycle);
    }

    /**
     * @param string|null $constraint The require.php constraint, such as ^8.2
     * @param string|null $platform   The config.platform.php version, such as 8.3.0
     */
    public function php(?string $constraint, ?string $platform = null): ?SupportStatus
    {
        if ($platform !== null && preg_match('/^(\d+)\.(\d+)/', $platform, $match)) {
            return $this->status('PHP', 'php', $match[1] . '.' . $match[2], self::PLATFORM);
        }

        $lowest = $constraint !== null ? self::lowestVersion($constraint) : null;

        return $lowest !== null ? $this->status('PHP', 'php', $lowest, self::LOWEST) : null;
    }

    /**
     * The lowest major.minor version that a Composer constraint allows, such as 8.2 for "^8.2 || ^8.4".
     */
    public static function lowestVersion(string $constraint): ?string
    {
        $lowest = null;

        foreach (preg_split('/\s*\|\|?\s*/', trim($constraint)) ?: [] as $alternative) {
            // The first bound that is not an upper limit or an exclusion
            preg_match_all('/(<=?|>=?|!=|\^|~|=)?\s*v?(\d+)(?:\.(\d+|\*|x))?/i', $alternative, $bounds, PREG_SET_ORDER);

            foreach ($bounds as $bound) {
                if (str_starts_with($bound[1], '<') || $bound[1] === '!=') {
                    continue;
                }

                $minor   = isset($bound[3]) && ctype_digit($bound[3]) ? $bound[3] : '0';
                $version = $bound[2] . '.' . $minor;

                if ($lowest === null || version_compare($version, $lowest, '<')) {
                    $lowest = $version;
                }

                break;
            }
        }

        return $lowest;
    }

    private function status(string $product, string $key, string $cycle, ?string $basis = null): SupportStatus
    {
        $cycles = $this->data[$key];
        $dates  = $cycles[$cycle] ?? null;

        if ($dates === null) {
            $known = array_keys($cycles);
            usort($known, static fn ($a, $b) => version_compare((string) $a, (string) $b));
            $isOlder = $known !== [] && version_compare($cycle, (string) $known[0], '<');

            return new SupportStatus($product, $cycle, $isOlder ? SupportState::ENDED : SupportState::UNKNOWN, basis: $basis);
        }

        $security = $dates['security_fixes'] ?? null;
        $bugFixes = $dates['bug_fixes'] ?? null;

        if ($security !== null && $security <= $this->today) {
            return new SupportStatus($product, $cycle, SupportState::ENDED, $security, basis: $basis);
        }

        $endsSoon = $security !== null
            && (strtotime($security) - strtotime($this->today)) / 86400 <= SupportStatus::SOON_DAYS;

        if ($bugFixes !== null && $bugFixes <= $this->today) {
            return new SupportStatus($product, $cycle, SupportState::SECURITY, $security, $endsSoon, $basis);
        }

        return new SupportStatus($product, $cycle, SupportState::SUPPORTED, $bugFixes ?? $security, $endsSoon, $basis);
    }
}
