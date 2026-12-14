<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\Project;

/**
 * Asks the user questions. Cancelling a question counts as choosing nothing.
 */
interface Prompter
{
    /**
     * @param non-empty-list<Project> $projects
     * @return list<Project> In the same order as $projects
     */
    public function selectProjects(array $projects): array;

    public function confirm(string $question, bool $default): bool;
}
