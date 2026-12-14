<?php

declare(strict_types=1);

namespace Orchard\Ui;

use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Builds lines that fit the screen. Text from projects and Composer can contain
 * anything, so control characters are removed and formatting tags are escaped.
 */
final class Line
{
    /**
     * @param string|array{string, string} ...$parts Plain text, or text with a style such as "fg=gray"
     */
    public static function format(int $width, string|array ...$parts): string
    {
        $line = '';

        foreach ($parts as $part) {
            [$text, $style] = is_array($part) ? $part : [$part, ''];

            $text   = self::fit(self::clean($text), $width);
            $width -= mb_strwidth($text);

            if ($text !== '') {
                $line .= $style !== ''
                    ? sprintf('<%s>%s</>', $style, OutputFormatter::escape($text))
                    : OutputFormatter::escape($text);
            }
        }

        return $line;
    }

    /**
     * Shorten or pad text to exactly $width columns.
     */
    public static function cell(string $text, int $width): string
    {
        $text = self::fit(self::clean($text), $width);

        return $text . str_repeat(' ', max(0, $width - mb_strwidth($text)));
    }

    /**
     * @return list<string>
     */
    public static function wrap(string $text, int $width): array
    {
        $width = max(1, $width);
        $lines = [];

        foreach (preg_split('/\R/', mb_scrub($text)) ?: [] as $line) {
            preg_match_all(sprintf('~.{1,%1$d}(?:\s+|$)|\S{1,%1$d}~u', $width), self::clean($line), $matches);
            array_push($lines, ...array_map('rtrim', $matches[0] ?: ['']));
        }

        return $lines;
    }

    private static function clean(string $text): string
    {
        return (string) preg_replace('~[\x00-\x1F\x7F-\x{9F}]~u', ' ', mb_scrub($text));
    }

    private static function fit(string $text, int $width): string
    {
        return $width > 0 ? mb_strimwidth($text, 0, $width, '…') : '';
    }
}
