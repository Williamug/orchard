<?php

declare(strict_types=1);

namespace Orchard\DTO;

enum UpdateStatus: string
{
    case SUCCESS = 'success';
    case SKIPPED = 'skipped';
    case FAILED  = 'failed';
}
