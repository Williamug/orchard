<?php

declare(strict_types=1);

namespace Orchard\Ui;

/**
 * The leaf of the dashboard and the menu bar app, as close as two characters get.
 */
final class Logo
{
    public const LEAF  = '◢◤';
    public const STYLE = 'fg=#34a853';

    /** The leaf and the name, with formatting tags */
    public const NAME = '<' . self::STYLE . '>' . self::LEAF . '</> Orchard';
}
