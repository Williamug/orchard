<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\PackageChange;

class LockFileComparer
{
    /**
     * Read the locked package versions of a project.
     *
     * @return array<string, string> Versions by package name, empty without a readable lock file
     */
    public function snapshot(string $path): array
    {
        $lock     = $this->readJson($path . '/composer.lock');
        $versions = [];

        foreach ([...$lock['packages'] ?? [], ...$lock['packages-dev'] ?? []] as $package) {
            $version = $package['version'];

            // A branch keeps its version when it moves, so the commit is needed to see changes
            if (str_starts_with($version, 'dev-') || str_ends_with($version, '-dev')) {
                $commit  = $package['source']['reference'] ?? $package['dist']['reference'] ?? '';
                $version = rtrim($version . ' ' . substr($commit, 0, 7));
            }

            $versions[$package['name']] = $version;
        }

        return $versions;
    }

    /**
     * Compare the current lock file with an earlier snapshot.
     *
     * @param array<string, string> $before
     * @return list<PackageChange> Direct dependencies first, then by name
     */
    public function changesSince(array $before, string $path): array
    {
        $after    = $this->snapshot($path);
        $composer = $this->readJson($path . '/composer.json');
        $required = array_change_key_case([...$composer['require'] ?? [], ...$composer['require-dev'] ?? []]);
        $changes  = [];

        foreach (array_keys($before + $after) as $name) {
            $from = $before[$name] ?? null;
            $to   = $after[$name] ?? null;

            if ($from !== $to) {
                $changes[] = new PackageChange($name, $from, $to, isset($required[strtolower($name)]));
            }
        }

        usort($changes, static fn (PackageChange $a, PackageChange $b) => [$b->direct, $a->name] <=> [$a->direct, $b->name]);

        return $changes;
    }

    /**
     * @return array<string, mixed>
     */
    private function readJson(string $file): array
    {
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($data) ? $data : [];
    }
}
