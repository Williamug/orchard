<?php

declare(strict_types=1);

namespace Orchard\Ui;

/**
 * Something a key press asks for that goes beyond changing what is shown.
 */
enum Action
{
    case QUIT;
    case REFRESH;
    case PREVIEW_UPDATE;
    case PREVIEW_SECURITY_UPDATE;
    case START_UPDATE;
    case STOP_UPDATE;
}
