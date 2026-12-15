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

    /**
     * Ask whether to update Composer packages, npm packages or both. Both are chosen unless the user changes it.
     *
     * @param int $npmProjects How many of the $projects projects use npm
     * @return list<string> composer and/or npm, or none to update nothing
     */
    public function selectPackageManagers(int $npmProjects, int $projects): array;

    public function confirm(string $question, bool $default): bool;
}
