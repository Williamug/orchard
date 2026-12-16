<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\PackageChange;
use Orchard\DTO\Project;
use Orchard\DTO\UpdateResult;
use Orchard\DTO\UpdateStatus;
use Orchard\Exception\OrchardException;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Exception\RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Commits updates, and opens pull requests for them with the GitHub CLI.
 */
class GitPublisher
{
    private const SUBJECT = 'chore(deps): update Composer dependencies';
    private const SUBJECTS = [
        'composer' => self::SUBJECT,
        'npm'      => 'chore(deps): update npm dependencies',
        'both'     => 'chore(deps): update Composer and npm dependencies',
    ];

    // Lock files that the updates write, and that need no mention
    private const LOCK_FILES = ['composer.lock', 'package-lock.json', 'package.json'];

    private const MAX_LISTED_FILES = 20;

    // Nobody can see a question that git or gh asks
    private const ENV = ['GIT_TERMINAL_PROMPT' => '0', 'GH_PROMPT_DISABLED' => '1'];

    public function __construct(
        private readonly GitGuard $gitGuard,
        private readonly GitBranchManager $branches,
        private readonly WorktreeManager $worktrees,
    ) {}

    /**
     * @throws OrchardException if pull requests cannot be created at all
     */
    public function assertCanOpenPullRequests(): void
    {
        try {
            // Only shows whether there is a login. The token itself is not used.
            $process = new Process(['gh', 'auth', 'token'], env: self::ENV);
            $ready   = $process->run() === 0;
        } catch (ProcessException) {
            $ready = false;
        }

        if (!$ready) {
            throw OrchardException::pullRequestsUnavailable();
        }
    }

    /**
     * Find out where pull requests would go, without changing anything.
     *
     * @param list<Project> $projects
     * @return array<string, array{base: string, default: string|null}>
     *     By project path. The default branch is null if the remote did not tell.
     */
    public function targets(array $projects, int $timeout = 0, ?string $target = null): array
    {
        $byRoot  = [];
        $targets = [];

        foreach ($projects as $project) {
            $root = $this->gitGuard->getRoot($project->path);

            if ($root === null) {
                continue;
            }

            if (!array_key_exists($root, $byRoot)) {
                $base          = $this->branches->getRemoteBase($root, $target);
                $byRoot[$root] = $base === null ? null : [
                    'base'    => $base['remoteName'],
                    'default' => $this->defaultBranch($root, $base['remote'], $timeout),
                ];
            }

            if ($byRoot[$root] !== null) {
                $targets[$project->path] = $byRoot[$root];
            }
        }

        return $targets;
    }

    /**
     * Ask the remote, as the local copy of this setting can be missing or outdated.
     */
    private function defaultBranch(string $root, string $remote, int $timeout): ?string
    {
        try {
            $output = $this->run(['git', 'ls-remote', '--symref', $remote, 'HEAD'], $root, $timeout);
        } catch (ProcessException) {
            return null;
        }

        return preg_match('~^ref: refs/heads/(\S+)\s+HEAD$~m', $output, $matches) === 1 ? $matches[1] : null;
    }

    /**
     * Commit the files that a successful update changed.
     *
     * @param int $timeout Seconds, or 0 for no limit. Commit hooks can be slow.
     */
    public function commit(UpdateResult $result, int $timeout = 0): UpdateResult
    {
        if ($result->status !== UpdateStatus::SUCCESS || $result->files === []) {
            return $result;
        }

        try {
            $root   = $this->gitGuard->getRoot($result->path()) ?? $result->path();
            $prefix = $this->run(['git', 'rev-parse', '--show-prefix'], $result->path());
            // An upgrade changes composer.json on purpose
            $expected = $result->upgrade !== null ? [...self::LOCK_FILES, 'composer.json'] : self::LOCK_FILES;
            $result   = $result->with(otherFiles: array_values(array_diff(
                $result->files,
                array_map(static fn (string $file) => $prefix . $file, $expected),
            )));

            $this->run(
                ['git', 'add', '--pathspec-from-file=-', '--pathspec-file-nul'],
                $root,
                $timeout,
                implode("\0", $result->files),
                ['GIT_LITERAL_PATHSPECS' => '1'],
            );
            $this->run(['git', 'commit', '--file=-'], $root, $timeout, $this->commitMessage($result, $root));

            return $result->with(commit: $this->run(['git', 'rev-parse', '--short', 'HEAD'], $root));
        } catch (ProcessException $e) {
            return $this->failed($result, 'Commit failed', $e);
        }
    }

    /**
     * Push the update branch of each repository, open a pull request for it and
     * remove the separate copies that the updates ran in.
     *
     * @param list<UpdateResult> $results
     * @return list<UpdateResult>
     */
    public function openPullRequests(array $results, int $timeout = 0): array
    {
        $repositories = [];

        foreach ($results as $index => $result) {
            if ($result->status === UpdateStatus::SUCCESS && $result->branch !== null) {
                $root = $this->gitGuard->getRoot($result->project->path);

                if ($root !== null) {
                    $repositories[$root][] = $index;
                }
            }
        }

        foreach ($repositories as $root => $indexes) {
            $step = 'Push failed';

            try {
                $branch = (string) $results[$indexes[0]]->branch;
                $base   = $this->worktrees->base($root);
                $start  = $this->worktrees->start($root);

                if ($base === null || $start === null) {
                    throw new RuntimeException('The update did not run in a separate copy.');
                }
                $url    = null;

                // Includes commits of an earlier run that could not be pushed
                if ($this->run(['git', 'rev-list', '--count', "$start..$branch"], $root) !== '0') {
                    $this->run(
                        ['git', 'push', '--set-upstream', $base['remote'], "refs/heads/$branch:refs/heads/$branch"],
                        $root,
                        $timeout,
                    );

                    $step = 'Pull request failed';
                    $url  = $this->findPullRequest($root, $branch, $timeout)
                        ?? $this->createPullRequest($root, $branch, $start, $base['remoteName'], $timeout);

                    $this->rememberPullRequest($root, $branch, $url);
                }

                foreach ($indexes as $index) {
                    $results[$index] = $results[$index]->with(pullRequest: $url);
                }
            } catch (ProcessException $e) {
                foreach ($indexes as $index) {
                    $results[$index] = $this->failed($results[$index], $step, $e);
                }
            } finally {
                // A branch that could not be pushed stays, so that the next run can continue on it
                $this->worktrees->close($root);
            }
        }

        return $results;
    }

    /**
     * So that the dashboards can link to it while the update waits to be merged.
     */
    private function rememberPullRequest(string $root, string $branch, string $url): void
    {
        try {
            $this->run(['git', 'config', sprintf('branch.%s.%s', $branch, GitGuard::PULL_REQUEST_KEY), $url], $root);
        } catch (ProcessException) {
            // Only the link is lost
        }
    }

    private function findPullRequest(string $root, string $branch, int $timeout): ?string
    {
        $output = $this->run(
            ['gh', 'pr', 'list', '--head', $branch, '--state', 'open', '--json', 'url,isCrossRepository'],
            $root,
            $timeout,
        );

        foreach (json_decode($output, true) ?: [] as $pullRequest) {
            // A fork can have a branch with the same name
            if (!$pullRequest['isCrossRepository']) {
                return $pullRequest['url'];
            }
        }

        return null;
    }

    private function createPullRequest(string $root, string $branch, string $start, string $base, int $timeout): string
    {
        $log     = $this->run(['git', 'log', '--reverse', '--format=%s%x00%b%x00', "$start..$branch"], $root);
        $commits = array_chunk(array_map('trim', explode("\0", rtrim($log, "\0"))), 2);

        [$title, $body] = count($commits) === 1
            ? [$commits[0][0], $commits[0][1] ?? '']
            : [$this->combinedSubject(array_column($commits, 0)), implode("\n\n", array_map(
                static fn (array $commit) => '### ' . $commit[0] . "\n\n" . ($commit[1] ?? ''),
                $commits,
            ))];

        $output = $this->run(
            ['gh', 'pr', 'create', '--head', $branch, '--base', $base, '--title', $title, '--body-file', '-'],
            $root,
            $timeout,
            $body,
        );
        $lines  = explode("\n", $output);

        return trim(end($lines));
    }

    private function commitMessage(UpdateResult $result, string $root): string
    {
        $managers = array_unique(array_column($result->changes, 'manager'));
        $kind     = count($managers) > 1 ? 'both' : ($managers === [PackageChange::NPM] ? 'npm' : 'composer');
        $upgrade  = $result->upgrade;
        $subject  = $upgrade !== null ? sprintf('chore(deps): upgrade %s to %s', $upgrade['package'], $upgrade['to']) : self::SUBJECTS[$kind];
        $subject .= realpath($result->path()) === realpath($root) ? '' : ' in ' . $result->project->name;

        $line = static fn (PackageChange $change) => '- ' . match (null) {
            $change->from => sprintf('%s: added %s', $change->name, $change->to),
            $change->to   => sprintf('%s: removed %s', $change->name, $change->from),
            default       => sprintf('%s: %s → %s', $change->name, $change->from, $change->to),
        };

        $composer = array_filter($result->changes, static fn (PackageChange $change) => $change->manager === PackageChange::COMPOSER);
        $npm      = array_filter($result->changes, static fn (PackageChange $change) => $change->manager === PackageChange::NPM);
        $changes  = array_map($line, $composer);

        if ($upgrade !== null) {
            array_unshift($changes, sprintf('composer.json: %s %s → %s', $upgrade['package'], $upgrade['from'], $upgrade['to']), '');
        }

        if ($npm !== []) {
            // npm locks hundreds of packages, so only the project's own are listed
            $direct   = array_filter($npm, static fn (PackageChange $change) => $change->direct);
            $indirect = count($npm) - count($direct);

            if ($composer !== []) {
                $changes[] = '';
                $changes[] = 'npm:';
            }

            array_push($changes, ...array_map($line, $direct));

            if ($indirect > 0) {
                $changes[] = sprintf('- %d other npm package(s)', $indirect);
            }
        }

        $files = array_map(
            static fn (string $file) => '- ' . $file,
            array_slice($result->otherFiles, 0, self::MAX_LISTED_FILES),
        );
        $hidden = count($result->otherFiles) - count($files);

        if ($files !== []) {
            array_unshift($files, 'Also changed while Composer ran, usually by its scripts:', '');
        }

        if ($hidden > 0) {
            $files[] = sprintf('- and %d more', $hidden);
        }

        $notes = $upgrade === null ? '' : implode("\n", [
            $upgrade['checks'] !== []
                ? 'Checks that passed: ' . implode(', ', array_map(static fn (string $check) => '`' . $check . '`', $upgrade['checks']))
                : 'No checks ran.',
            sprintf('A new major version can need changes to your code even when the checks pass. Read the upgrade guide of %s before merging.', $upgrade['package']),
        ]);

        $sections = array_filter([$subject, implode("\n", $changes), $notes, implode("\n", $files)]);

        return implode("\n\n", $sections) . "\n";
    }

    /**
     * A title for several commits, which can each name their own project.
     *
     * @param list<string> $subjects
     */
    private function combinedSubject(array $subjects): string
    {
        // Upgrades of one package, in projects that share a repository
        if (preg_match('~^(chore\(deps\): upgrade \S+ to .+?)(?: in [^ ]+)?$~', $subjects[0], $match) === 1) {
            return $match[1];
        }

        $hasNpm      = array_filter($subjects, static fn (string $s) => str_contains($s, 'npm')) !== [];
        $hasComposer = array_filter($subjects, static fn (string $s) => str_contains($s, 'Composer')) !== [];

        return self::SUBJECTS[$hasNpm && $hasComposer ? 'both' : ($hasNpm ? 'npm' : 'composer')];
    }

    private function failed(UpdateResult $result, string $reason, ProcessException $e): UpdateResult
    {
        return $result->with(status: UpdateStatus::FAILED, reason: $reason, errorOutput: $e->getMessage());
    }

    /**
     * @param list<string>          $command
     * @param array<string, string> $env
     * @throws ProcessException with the error output as its message
     */
    private function run(array $command, string $path, int $timeout = 0, ?string $input = null, array $env = []): string
    {
        $process = new Process($command, $path, [...self::ENV, ...$env], $input, $timeout ?: null);

        if ($process->run() !== 0) {
            // Hooks often report on stdout
            throw new RuntimeException(
                trim($process->getErrorOutput() . "\n" . $process->getOutput())
                    ?: sprintf('%s exited with code %d', $command[0], $process->getExitCode()),
            );
        }

        return trim($process->getOutput());
    }
}
