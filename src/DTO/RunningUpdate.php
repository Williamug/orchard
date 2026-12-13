<?php

declare(strict_types=1);

namespace Orchard\DTO;

final readonly class RunningUpdate
{
    public function __construct(
        public Project $project,
        public float $seconds,
        /** Latest line printed by Composer */
        public string $activity,
    ) {}
}
