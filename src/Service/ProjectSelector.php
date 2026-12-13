<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\Project;
use Symfony\Component\Console\Exception\InvalidArgumentException;

class ProjectSelector
{
    /**
     * Find the projects named in an answer such as "0, my-app, 4".
     *
     * Numbers are positions in $projects and take priority over names. The
     * result keeps the order of $projects.
     *
     * @param list<Project> $projects
     * @return list<Project>
     * @throws InvalidArgumentException if part of the answer is unknown or ambiguous
     */
    public function select(array $projects, string $answer): array
    {
        $selected = [];

        foreach (explode(',', $answer) as $value) {
            $value = trim($value);

            if ($value !== '') {
                $selected[$this->findIndex($projects, $value)] = true;
            }
        }

        return array_values(array_intersect_key($projects, $selected));
    }

    /**
     * @param list<Project> $projects
     */
    private function findIndex(array $projects, string $value): int
    {
        if (ctype_digit($value) && isset($projects[(int) $value])) {
            return (int) $value;
        }

        $matches = array_keys(array_filter($projects, static fn (Project $p) => $p->name === $value));

        return match (count($matches)) {
            0       => throw new InvalidArgumentException(sprintf('No project matches "%s".', $value)),
            1       => $matches[0],
            default => throw new InvalidArgumentException(sprintf(
                'Several projects are named "%s". Use a number instead: %s.',
                $value,
                implode(', ', $matches),
            )),
        };
    }
}
