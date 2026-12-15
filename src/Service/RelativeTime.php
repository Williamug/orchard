<?php

declare(strict_types=1);

namespace Orchard\Service;

/**
 * Dates as people say them, such as "3 months ago".
 */
final class RelativeTime
{
    /**
     * @param string|null $date An ISO 8601 date
     * @param int|null    $now  A timestamp, for tests
     */
    public static function since(?string $date, ?int $now = null): ?string
    {
        $time = $date !== null ? strtotime($date) : false;

        if ($time === false) {
            return null;
        }

        $days = intdiv(max(0, ($now ?? time()) - $time), 86400);

        return match (true) {
            $days === 0  => 'today',
            $days === 1  => 'yesterday',
            $days < 14   => sprintf('%d days ago', $days),
            $days < 60   => sprintf('%d weeks ago', intdiv($days, 7)),
            $days < 730  => sprintf('%d months ago', intdiv($days, 30)),
            default      => sprintf('%d years ago', intdiv($days, 365)),
        };
    }
}
