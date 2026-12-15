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
     * Read the locked package versions in package-lock.json.
     *
     * @return array<string, string> Versions by package, empty without a readable lock file.
     *                               A package inside another one is named like vite/node_modules/esbuild.
     */
    public function npmSnapshot(string $path): array
    {
        $versions = [];

        foreach ($this->readJson($path . '/package-lock.json')['packages'] ?? [] as $location => $package) {
            // The project itself is listed under an empty location
            if (str_starts_with((string) $location, 'node_modules/') && isset($package['version'])) {
                $versions[substr((string) $location, strlen('node_modules/'))] = (string) $package['version'];
            }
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
        $composer = $this->readJson($path . '/composer.json');

        return $this->compare($before, $this->snapshot($path), [...$composer['require'] ?? [], ...$composer['require-dev'] ?? []], PackageChange::COMPOSER);
    }

    /**
     * Compare the current package-lock.json with an earlier snapshot.
     *
     * @param array<string, string> $before
     * @return list<PackageChange> Direct dependencies first, then by name
     */
    public function npmChangesSince(array $before, string $path): array
    {
        $npm = $this->readJson($path . '/package.json');

        return $this->compare($before, $this->npmSnapshot($path), [
            ...$npm['dependencies'] ?? [],
            ...$npm['devDependencies'] ?? [],
            ...$npm['optionalDependencies'] ?? [],
        ], PackageChange::NPM);
    }

    /**
     * @param array<string, string> $before
     * @param array<string, string> $after
     * @param array<string, mixed>  $required Packages that the project requires itself
     * @return list<PackageChange>
     */
    private function compare(array $before, array $after, array $required, string $manager): array
    {
        $required = array_change_key_case($required);
        $changes  = [];

        foreach (array_keys($before + $after) as $name) {
            $from = $before[$name] ?? null;
            $to   = $after[$name] ?? null;

            if ($from !== $to) {
                $changes[] = new PackageChange((string) $name, $from, $to, isset($required[strtolower((string) $name)]), $manager);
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
