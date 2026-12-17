<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\Project;
use Orchard\Exception\OrchardException;
use Symfony\Component\Finder\Exception\AccessDeniedException;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;

class ProjectScanner
{
    /**
     * Installed dependencies can themselves require laravel/framework, and must
     * never be treated as projects.
     */
    private const IGNORED_DIRECTORIES = ['vendor', 'node_modules'];

    /**
     * Laravel projects in here are examples that a project's tests use.
     */
    private const TEST_DIRECTORIES = ['tests', 'Tests'];

    // The update branches to look for, from the configuration
    private string $branchPrefix = 'chore/orchard-update';

    public function __construct(
        private readonly LaravelDetector $detector,
        private readonly GitGuard $gitGuard,
        private readonly SupportPolicy $support = new SupportPolicy(),
    ) {}

    public function useBranchPrefix(string $prefix): void
    {
        $this->branchPrefix = $prefix;
    }

    /**
     * Find Laravel projects in each base path, which can itself be one, and read their state.
     *
     * @param string|list<string> $basePaths
     * @param list<string>        $exclude
     * @return list<Project>
     */
    public function scan(string|array $basePaths, bool $recursive = false, array $exclude = []): array
    {
        $found = [];

        foreach ((array) $basePaths as $basePath) {
            foreach ($this->find($basePath, $recursive, $exclude) as $path => $name) {
                // One folder can be inside another
                $found[realpath((string) $path) ?: $path] ??= [(string) $path, (string) $name];
            }
        }

        return array_map(fn (array $project) => $this->inspect(...$project), array_values($found));
    }

    /**
     * Only find the projects, which is quick.
     *
     * @param list<string> $exclude
     * @return array<string, string> Names by path
     */
    public function find(string $basePath, bool $recursive = false, array $exclude = []): array
    {
        $paths = [];
        $depth    = $recursive ? '>= 0' : '<= 1';

        $finder = (new Finder())
            ->files()
            ->name('composer.json')
            ->depth($depth)
            ->exclude(self::IGNORED_DIRECTORIES)
            ->ignoreDotFiles(false)
            ->ignoreVCS(true)
            ->sortByName()
            ->in($basePath);

        foreach ($this->iterate($finder) as $file) {
            $projectPath = $file->getPath();
            $projectName = basename($projectPath);

            // Only resolve paths without a usable name, so that symlinks keep theirs
            if (in_array($projectName, ['.', '..'], true)) {
                $projectName = basename(realpath($projectPath) ?: $projectPath);
            }

            // Skip excluded projects
            if (in_array($projectName, $exclude, true)) {
                continue;
            }

            // Must be a Laravel project
            if (!$this->detector->isLaravel($projectPath)) {
                continue;
            }

            $paths[$projectPath] = $projectName;
        }

        return array_filter(
            $paths,
            fn (string $path) => !$this->isTestExample($path, array_keys($paths)),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Read the current state of a project.
     */
    public function inspect(string $path, string $name): Project
    {
        $isGitRepo     = $this->gitGuard->isRepo($path);
        $laravel       = $this->detector->getLaravelVersion($path);
        $phpConstraint = $this->detector->getPhpConstraint($path);
        $uncommitted   = $isGitRepo ? $this->gitGuard->uncommittedFiles($path) : null;

        return new Project(
            name: $name,
            path: $path,
            laravelVersion: $laravel,
            phpConstraint: $phpConstraint,
            isGitRepo: $isGitRepo,
            isGitClean: $isGitRepo && ($uncommitted !== null ? $uncommitted === [] : $this->gitGuard->isClean($path)),
            laravelSupport: $this->support->laravel($laravel),
            phpSupport: $this->support->php($phpConstraint, $this->detector->getPhpPlatform($path)),
            lastCommit: $isGitRepo ? $this->gitGuard->lastCommitDate($path) : null,
            packagesUpdated: $isGitRepo ? $this->gitGuard->lastCommitDate($path, ['composer.lock', 'package-lock.json']) : null,
            uncommittedFiles: $uncommitted,
            pendingUpdates: $isGitRepo ? $this->gitGuard->pendingUpdates($path, $this->branchPrefix) : [],
        );
    }

    /**
     * @param list<string> $projectPaths
     */
    private function isTestExample(string $path, array $projectPaths): bool
    {
        foreach ($projectPaths as $projectPath) {
            $base = rtrim($projectPath, '/\\');

            // Finder can mix both separators on Windows
            if (str_starts_with($path, $base) && in_array($path[strlen($base)] ?? '', ['/', '\\'], true)) {
                $first = strtok(substr($path, strlen($base) + 1), '/\\');

                if (in_array($first, self::TEST_DIRECTORIES, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return iterable<SplFileInfo>
     */
    private function iterate(Finder $finder): iterable
    {
        try {
            yield from $finder;
        } catch (AccessDeniedException $e) {
            throw OrchardException::scanFailed($e->getMessage());
        }
    }
}
