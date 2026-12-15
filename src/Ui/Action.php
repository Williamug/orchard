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
    /** Composer or npm was turned on or off in the preview */
    case CHANGE_MANAGERS;
    case START_UPDATE;
    case STOP_UPDATE;
}
