<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\PackageChange;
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

    // Nobody can see a question that git or gh asks
    private const ENV = ['GIT_TERMINAL_PROMPT' => '0', 'GH_PROMPT_DISABLED' => '1'];

    public function __construct(
        private readonly GitGuard $gitGuard,
        private readonly GitBranchManager $branches,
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
            $root = $this->gitGuard->getRoot($result->project->path) ?? $result->project->path;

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
     * return to the branch that the update started from.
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
                $base   = $this->branches->getPushedBase($root, $branch)
                    ?? throw new RuntimeException('The branch to merge into is no longer up to date with its remote.');
                $url    = null;

                // Includes commits of an earlier run that could not be pushed
                if ($this->run(['git', 'rev-list', '--count', "{$base['name']}..$branch"], $root) !== '0') {
                    $this->run(
                        ['git', 'push', '--set-upstream', $base['remote'], "refs/heads/$branch:refs/heads/$branch"],
                        $root,
                        $timeout,
                    );

                    $step = 'Pull request failed';
                    $url  = $this->findPullRequest($root, $branch, $timeout)
                        ?? $this->createPullRequest($root, $branch, $base, $timeout);
                }

                foreach ($indexes as $index) {
                    $results[$index] = $results[$index]->with(pullRequest: $url);
                }
            } catch (ProcessException $e) {
                foreach ($indexes as $index) {
                    $results[$index] = $this->failed($results[$index], $step, $e);
                }

                continue;
            }

            // Another project in the repository may have failed. Its changes belong to the update branch.
            if ($this->gitGuard->isClean($root)) {
                $this->branches->leave($root, $branch, $base['name'], delete: $url === null);
            }
        }

        return $results;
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

    /**
     * @param array{name: string, remote: string, remoteName: string} $base
     */
    private function createPullRequest(string $root, string $branch, array $base, int $timeout): string
    {
        $log     = $this->run(['git', 'log', '--reverse', '--format=%s%x00%b%x00', "{$base['name']}..$branch"], $root);
        $commits = array_chunk(array_map('trim', explode("\0", rtrim($log, "\0"))), 2);

        [$title, $body] = count($commits) === 1
            ? [$commits[0][0], $commits[0][1] ?? '']
            : [self::SUBJECT, implode("\n\n", array_map(
                static fn (array $commit) => '### ' . $commit[0] . "\n\n" . ($commit[1] ?? ''),
                $commits,
            ))];

        $output = $this->run(
            ['gh', 'pr', 'create', '--head', $branch, '--base', $base['remoteName'], '--title', $title, '--body-file', '-'],
            $root,
            $timeout,
            $body,
        );
        $lines  = explode("\n", $output);

        return trim(end($lines));
    }

    private function commitMessage(UpdateResult $result, string $root): string
    {
        $subject = realpath($result->project->path) === realpath($root)
            ? self::SUBJECT
            : self::SUBJECT . ' in ' . $result->project->name;

        $changes = array_map(static fn (PackageChange $change) => '- ' . match (null) {
            $change->from => sprintf('%s: added %s', $change->name, $change->to),
            $change->to   => sprintf('%s: removed %s', $change->name, $change->from),
            default       => sprintf('%s: %s → %s', $change->name, $change->from, $change->to),
        }, $result->changes);

        return rtrim($subject . "\n\n" . implode("\n", $changes)) . "\n";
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
