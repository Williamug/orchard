<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\RunningUpdate;
use Orchard\DTO\UpdateResult;

interface UpdateListener
{
    /**
     * Called several times per second while updates are running.
     *
     * @param list<RunningUpdate> $running
     */
    public function progress(array $running, int $finished, int $total): void;

    /**
     * Called once per project, in the order they finish.
     */
    public function finished(UpdateResult $result): void;
}
