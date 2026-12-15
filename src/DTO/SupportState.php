<?php

declare(strict_types=1);

namespace Orchard\DTO;

enum SupportState: string
{
    /** Gets bug and security fixes */
    case SUPPORTED = 'supported';
    /** Gets only security fixes */
    case SECURITY = 'security';
    /** Gets no fixes at all */
    case ENDED = 'ended';
    /** Newer than the data Orchard has */
    case UNKNOWN = 'unknown';
}
