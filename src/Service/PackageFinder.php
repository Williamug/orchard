<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\PackageUsage;
use Orchard\DTO\Project;
use Symfony\Component\Process\Process;

/**
 * Where a package is used, and its latest version. Reads composer.json, package.json and their lock files,
 * so projects don't need their dependencies installed.
 */
class PackageFinder
{
    /**
     * npm names start with @ or have no vendor: @inertiajs/vue3, vite. Composer names always do: livewire/livewire.
     */
    public static function manager(string $package): string
    {
        return str_starts_with($package, '@') || !str_contains($package, '/') ? PackageUsage::NPM : PackageUsage::COMPOSER;
    }

    /**
     * @return PackageUsage|null Null if the project neither requires nor installs the package
     */
    public function find(Project $project, string $package): ?PackageUsage
    {
        return self::manager($package) === PackageUsage::NPM
            ? $this->findNpm($project, $package)
            : $this->findComposer($project, strtolower($package));
    }

    /**
     * The newest stable version, from the project's own repositories, so private ones count too.
     *
     * @param string $cwd A project that uses the package
     */
    public function latest(string $package, string $cwd, int $timeout = 60): ?string
    {
        if (self::manager($package) === PackageUsage::NPM) {
            $process = new Process(['npm', 'view', $package, 'version', '--json'], $cwd, null, null, $timeout);
            $process->run();
            $version = json_decode($process->getOutput(), true);

            return $process->isSuccessful() && is_string($version) ? $version : null;
        }

        $process = new Process(['composer', 'show', $package, '--all', '--format=json', '--no-interaction', '--no-ansi'], $cwd, null, null, $timeout);
        $process->run();
        $data = json_decode($process->getOutput(), true);

        foreach (is_array($data['versions'] ?? null) ? $data['versions'] : [] as $version) {
            if (is_string($version) && preg_match('/^v?\d+(\.\d+)*$/', $version) === 1) {
                return $version;
            }
        }

        return null;
    }

    private function findComposer(Project $project, string $package): ?PackageUsage
    {
        $json = $this->read($project->path . '/composer.json');
        $lock = $this->read($project->path . '/composer.lock');

        // Composer names are case-insensitive
        $require    = array_change_key_case(is_array($json['require'] ?? null) ? $json['require'] : []);
        $requireDev = array_change_key_case(is_array($json['require-dev'] ?? null) ? $json['require-dev'] : []);
        $constraint = $require[$package] ?? null;
        $dev        = false;

        if ($constraint === null && isset($requireDev[$package])) {
            [$constraint, $dev] = [$requireDev[$package], true];
        }

        $installed = null;

        foreach (['packages' => false, 'packages-dev' => true] as $key => $isDev) {
            foreach (is_array($lock[$key] ?? null) ? $lock[$key] : [] as $locked) {
                if (strtolower((string) ($locked['name'] ?? '')) === $package) {
                    $installed = (string) ($locked['version'] ?? '');
                    $dev       = $constraint === null ? $isDev : $dev;
                }
            }
        }

        return $constraint === null && $installed === null
            ? null
            : new PackageUsage($project, PackageUsage::COMPOSER, is_string($constraint) ? $constraint : null, $installed ?: null, $dev);
    }

    private function findNpm(Project $project, string $package): ?PackageUsage
    {
        $json = $this->read($project->path . '/package.json');

        if ($json === null) {
            return null;
        }

        $lock       = $this->read($project->path . '/package-lock.json');
        $constraint = $json['dependencies'][$package] ?? null;
        $dev        = false;

        if ($constraint === null && isset($json['devDependencies'][$package])) {
            [$constraint, $dev] = [$json['devDependencies'][$package], true];
        }

        $locked    = $lock['packages']['node_modules/' . $package] ?? null;
        $installed = is_array($locked) && is_string($locked['version'] ?? null) ? $locked['version'] : null;

        if ($constraint === null && is_array($locked)) {
            $dev = (bool) ($locked['dev'] ?? false);
        }

        return $constraint === null && $installed === null
            ? null
            : new PackageUsage($project, PackageUsage::NPM, is_string($constraint) ? $constraint : null, $installed, $dev);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function read(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : null;
    }
}
