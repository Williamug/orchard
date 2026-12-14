<?php

declare(strict_types=1);

namespace Orchard\Ui;

/**
 * Names for the keys that are not plain characters.
 */
final class Key
{
    public const UP        = 'up';
    public const DOWN      = 'down';
    public const PAGE_UP   = 'page-up';
    public const PAGE_DOWN = 'page-down';
    public const HOME      = 'home';
    public const END       = 'end';
    public const ENTER     = 'enter';
    public const ESCAPE    = 'escape';
    public const BACKSPACE = 'backspace';
    public const CTRL_C    = 'ctrl-c';
    /** The terminal is gone */
    public const CLOSED    = 'closed';

    private const SEQUENCES = [
        "\e[A" => self::UP, "\eOA" => self::UP, "\e[B" => self::DOWN, "\eOB" => self::DOWN,
        "\e[5~" => self::PAGE_UP, "\e[6~" => self::PAGE_DOWN,
        "\e[H" => self::HOME, "\eOH" => self::HOME, "\e[1~" => self::HOME,
        "\e[F" => self::END, "\eOF" => self::END, "\e[4~" => self::END,
        "\r" => self::ENTER, "\n" => self::ENTER, "\e" => self::ESCAPE,
        "\x7F" => self::BACKSPACE, "\x08" => self::BACKSPACE, "\x03" => self::CTRL_C,
    ];

    /**
     * Split terminal input into keys. Unknown control sequences are dropped.
     *
     * @return list<string> Names from this class, or single characters
     */
    public static function parse(string $input): array
    {
        preg_match_all('~\e\[[0-9;?]*[A-Za-z\~]|\eO[A-Z]|[\x00-\x1F\x7F]|.~u', mb_scrub($input), $matches);

        $keys = array_map(
            static fn (string $key) => self::SEQUENCES[$key] ?? (preg_match('~^[\x00-\x1F]~', $key) === 1 ? null : $key),
            $matches[0],
        );

        return array_values(array_filter($keys, static fn (?string $key) => $key !== null));
    }
}
