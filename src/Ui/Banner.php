<?php

declare(strict_types=1);

namespace Orchard\Ui;

use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Console\Terminal;

/**
 * The leaf of the logo, drawn with braille characters. It grows from its stem while wind
 * moves through the orchard behind it.
 */
final class Banner
{
    public const WIDTH  = 66;
    public const HEIGHT = 13;

    private const FRAMES             = 36;
    private const FRAME_MICROSECONDS = 40_000;

    // The logo is 24 units wide. Its leaf goes from 4 to 20 in both directions.
    private const DOTS_PER_UNIT = 2.6;
    private const LEAF_X        = 3;
    private const LEAF_Y        = -5;

    /** Bits of the dots in a braille character, by row and column */
    private const BITS = [[0x01, 0x08], [0x02, 0x10], [0x04, 0x20], [0x40, 0x80]];

    /** Spreads dots evenly for every density */
    private const DITHER = [[0, 8, 2, 10], [12, 4, 14, 6], [3, 11, 1, 9], [15, 7, 13, 5]];

    private const LIGHT_SIDE = 'fg=#4cc76d';
    private const DARK_SIDE  = Logo::STYLE;

    private const TEXT_COLUMN = 43;
    private const TEXT        = [
        4 => ['TEND', 'fg=gray'],
        5 => ['ALL YOUR', 'options=bold'],
        6 => ['PROJECTS', 'options=bold'],
        8 => ['Orchard', Logo::STYLE],
    ];

    private static bool $wasShown = false;

    /**
     * Show the banner if someone is looking at a terminal that can draw it.
     * Once is enough for a command.
     *
     * @return bool Whether it was shown
     */
    public static function show(OutputInterface $output, string $version = ''): bool
    {
        if (self::$wasShown || !self::fits($output)) {
            return false;
        }

        self::$wasShown = true;
        $terminal       = new Terminal();

        $output->writeln('');

        // Moving up only works while the whole picture is on the screen
        if (getenv('ORCHARD_NO_ANIMATION') || $terminal->getHeight() < self::HEIGHT + 2) {
            $output->writeln([...self::frame(1.0, $version), '']);
            return true;
        }

        for ($i = 0; $i <= self::FRAMES; $i++) {
            $output->write(($i > 0 ? sprintf("\e[%dA", self::HEIGHT) : '') . implode("\n", self::frame($i / self::FRAMES, $version)) . "\n");

            if ($i < self::FRAMES) {
                usleep(self::FRAME_MICROSECONDS);
            }
        }

        $output->writeln('');

        return true;
    }

    /**
     * @param float $progress From 0, a bare field, to 1, the finished picture
     * @return list<string> Lines with formatting tags
     */
    public static function frame(float $progress, string $version = ''): array
    {
        // Fast at first, then slower
        $grown = 1 - (1 - min(1.0, $progress * 1.25)) ** 3;
        $lines = [];

        for ($row = 0; $row < self::HEIGHT; $row++) {
            $line  = '';
            $run   = '';
            $style = null;

            for ($column = 0; $column < self::WIDTH; $column++) {
                [$character, $next] = self::textAt($row, $column, $version) ?? self::cell($row, $column, $grown, $progress);

                if ($next !== $style && $run !== '') {
                    $line .= self::styled($run, $style);
                    $run   = '';
                }

                $style = $next;
                $run  .= $character;
            }

            $lines[] = $line . self::styled($run, $style);
        }

        return $lines;
    }

    public static function fits(OutputInterface $output): bool
    {
        return $output instanceof StreamOutput
            && $output->isDecorated()
            && $output->getVerbosity() >= OutputInterface::VERBOSITY_NORMAL
            && stream_isatty($output->getStream())
            && (new Terminal())->getWidth() >= self::WIDTH + 2
            // Fonts of the Linux console and the old Windows console have no braille
            && getenv('TERM') !== 'linux'
            && (PHP_OS_FAMILY !== 'Windows' || getenv('WT_SESSION') !== false);
    }

    private static function styled(string $text, ?string $style): string
    {
        return $style === null ? $text : sprintf('<%s>%s</>', $style, $text);
    }

    /**
     * @return array{string, string|null}|null The character and its style, or null outside the text
     */
    private static function textAt(int $row, int $column, string $version): ?array
    {
        $position = $column - self::TEXT_COLUMN;

        if (!isset(self::TEXT[$row])) {
            return null;
        }

        [$text, $style] = self::TEXT[$row];
        $text           = $text === 'Orchard' ? trim($text . ' ' . $version) : $text;

        return match (true) {
            $position >= 0 && $position < strlen($text)           => [$text[$position], $style],
            $position >= -2 && $position < strlen($text) + 2      => [' ', null],
            default                                               => null,
        };
    }

    /**
     * @return array{string, string|null}
     */
    private static function cell(int $row, int $column, float $grown, float $progress): array
    {
        $leaf  = 0;
        $field = 0;
        $light = 0;

        foreach (self::BITS as $dy => $bits) {
            foreach ($bits as $dx => $bit) {
                $x         = $column * 2 + $dx;
                $y         = $row * 4 + $dy;
                $threshold = (self::DITHER[$y % 4][$x % 4] + 0.5) / 16;
                $side      = self::leafSide($x, $y, $grown);

                if ($side !== null) {
                    $light += $side;
                    $leaf  |= $side !== 0 ? $bit : 0;
                } elseif (self::wind($x, $y, $progress) > $threshold) {
                    $field |= $bit;
                }
            }
        }

        // A character has one colour, so the field ends where the leaf begins
        return match (true) {
            $leaf !== 0  => [self::braille($leaf), $light > 0 ? self::LIGHT_SIDE : self::DARK_SIDE],
            $field !== 0 => [self::braille($field), 'fg=gray'],
            default      => [' ', null],
        };
    }

    /**
     * @return int|null 1 above the vein, -1 below it, 0 on it, or null outside the leaf
     */
    private static function leafSide(int $x, int $y, float $grown): ?int
    {
        if ($grown <= 0.0) {
            return null;
        }

        // It grows from the lower left end of the vein, where the stem is
        $unitX = 7.5 + (($x + 0.5 - self::LEAF_X) / self::DOTS_PER_UNIT - 7.5) / $grown;
        $unitY = 16.5 + (($y + 0.5 - self::LEAF_Y) / self::DOTS_PER_UNIT - 16.5) / $grown;

        // A circle with a square corner at the upper right, as in favicon.svg
        $isInside = hypot($unitX - 12, $unitY - 12) <= 8
            || ($unitX >= 12 && $unitX <= 20 && $unitY >= 4 && $unitY <= 12);

        if (!$isInside) {
            return null;
        }

        // The vein goes from 7.5, 16.5 to 17, 7
        $distance = ($unitX + $unitY - 24) / M_SQRT2;

        return match (true) {
            abs($distance) < 0.75 && $unitX >= 7.0 && $unitX <= 17.5 => 0,
            $distance < 0                                          => 1,
            default                                                => -1,
        };
    }

    /**
     * How dense the dots behind the leaf are, from 0 to 1.
     */
    private static function wind(int $x, int $y, float $progress): float
    {
        $time  = $progress * 5;
        $waves = sin($x * 0.075 - $time + sin($y * 0.13) * 1.4) + sin($y * 0.17 + $x * 0.03 - $time * 0.6);

        return 0.2 + 0.16 * $waves;
    }

    private static function braille(int $bits): string
    {
        // U+2800 and the dots, as UTF-8. This needs no extension.
        return "\xE2" . chr(0xA0 | $bits >> 6) . chr(0x80 | $bits & 0x3F);
    }
}
