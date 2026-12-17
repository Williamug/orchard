<?php

declare(strict_types=1);

namespace Orchard\Command;

use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use Orchard\DTO\Config;
use Orchard\DTO\PackageUsage;
use Orchard\DTO\Project;
use Orchard\DTO\UpdateResult;
use Orchard\Exception\OrchardException;
use Orchard\Service\ConfigLoader;
use Orchard\Service\GitPublisher;
use Orchard\Service\PackageFinder;
use Orchard\Service\Prompter;
use Orchard\Service\ProjectScanner;
use Orchard\Service\Reporter;
use Orchard\Service\TerminalPrompter;
use Orchard\Service\TextPrompter;
use Orchard\Service\UpdateOrchestrator;
use Orchard\Service\UpdateProgress;
use Orchard\Ui\Logo;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Helper\TableStyle;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Process\Process;

/**
 * Raises a Composer package's constraint to a new major version, on a new branch in each project.
 */
#[AsCommand(
    name: 'upgrade',
    description: 'Upgrade a Composer package to a new major version in every project that requires it, on a new branch.',
)]
class UpgradeCommand extends ProjectCommand
{
    public function __construct(
        ConfigLoader $configLoader,
        ProjectScanner $scanner,
        Reporter $reporter,
        private readonly UpdateOrchestrator $orchestrator,
        private readonly GitPublisher $publisher,
        private readonly PackageFinder $finder,
    ) {
        parent::__construct($configLoader, $scanner, $reporter);
    }

    protected function configure(): void
    {
        parent::configure();

        $this
            ->addArgument('package', InputArgument::REQUIRED, 'A Composer package, such as livewire/livewire')
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'The constraint to require, such as ^4.0 (default: the latest major version)')
            ->addOption('commit', null, InputOption::VALUE_NONE, 'Commit each successful upgrade')
            ->addOption('pull-request', null, InputOption::VALUE_NONE, 'Commit, push the branch and open a pull request on GitHub')
            ->addOption('base', null, InputOption::VALUE_REQUIRED, 'Branch for the pull request, instead of the one that is checked out')
            ->addOption('check', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Command that must succeed after each upgrade, such as "php artisan test" (overrides config)')
            ->addOption('no-checks', null, InputOption::VALUE_NONE, 'Do not run the configured checks')
            ->addOption('parallel', null, InputOption::VALUE_REQUIRED, 'Run N projects in parallel (default: from config)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would be upgraded, without changing anything');
    }

    protected function changesProjects(): bool
    {
        return true;
    }

    protected function handle(InputInterface $input, OutputInterface $output, Config $config, bool $json): int
    {
        $package = strtolower(trim((string) $input->getArgument('package')));

        if (PackageFinder::manager($package) !== PackageUsage::COMPOSER) {
            throw OrchardException::invalidConfig(sprintf(
                'orchard upgrade works with Composer packages, such as livewire/livewire. For npm, run "npm install %s@latest" in each project.',
                $package,
            ));
        }

        $dryRun   = (bool) $input->getOption('dry-run');
        $openPr   = (bool) $input->getOption('pull-request');
        $commit   = $openPr || $input->getOption('commit');
        $base     = $this->resolveBase($input, $openPr);
        $checks   = $this->resolveChecks($input, $config);
        $parallel = $this->resolveParallel($input, $config);
        $usages   = array_values(array_filter(array_map(
            fn (Project $project) => $this->finder->find($project, $package),
            $this->findProjects($input, $config),
        )));

        usort($usages, PackageUsage::oldestFirst(...));

        if ($usages === []) {
            return $this->nothing($output, $json, sprintf('No project uses %s.', $package));
        }

        $latest = $this->finder->latest($package, $usages[0]->project->path, $config->timeout ?: 60);
        $to     = $this->resolveTarget($input, $package, $latest);

        [$planned, $skipped] = $this->plan($usages, $to, $latest, inPlace: !$openPr);

        if (!$json) {
            $this->renderPlan($output, $package, $to, $latest, $planned, $skipped);
        }

        if ($planned === []) {
            return $this->finish($output, $json, $skipped, [], 0.0, 'Nothing to upgrade.');
        }

        if ($dryRun) {
            $wouldUpgrade = array_map(static fn (PackageUsage $usage) => UpdateResult::dryRun($usage->project)->with(packages: [$package]), $planned);

            return $this->finish($output, $json, [...$wouldUpgrade, ...$skipped], [], 0.0, 'Dry run: nothing was changed. Run it again without --dry-run to upgrade.');
        }

        if ($openPr) {
            $this->publisher->assertCanOpenPullRequests();
        }

        if (!$json && $input->isInteractive() && $this->isTerminal($output)) {
            $prompter = $this->createPrompter($input, $output);
            $chosen   = array_column($prompter->selectProjects(array_map(static fn (PackageUsage $usage) => $usage->project, $planned), 'upgrade'), 'path');
            $planned  = array_values(array_filter($planned, static fn (PackageUsage $usage) => in_array($usage->project->path, $chosen, true)));

            if ($planned === [] || !$prompter->confirm(sprintf('Upgrade %s to %s in %d project(s)?', $package, $to, count($planned)), true)) {
                $output->writeln('<comment>Cancelled. Nothing was upgraded.</comment>');

                return Command::SUCCESS;
            }

            $output->writeln('');
        }

        $branch   = $this->branchName($config, $package, $to);
        $projects = array_map(static fn (PackageUsage $usage) => $usage->project, $planned);
        $targets  = $openPr ? $this->publisher->targets($projects, $config->timeout, $base) : [];
        $requires = [];
        $from     = [];

        foreach ($planned as $usage) {
            $requires[$usage->project->path] = ['package' => $package, 'constraint' => $to, 'dev' => $usage->dev];
            $from[$usage->project->path]     = (string) $usage->constraint;
        }

        if (!$json) {
            $output->writeln(sprintf(
                '<info>Upgrading %d project(s) on branch %s%s…</info>',
                count($projects),
                $branch,
                $openPr ? ', each in a separate copy' : '',
            ));

            if ($checks === []) {
                $output->writeln('<comment>No checks run afterwards. Add --check="php artisan test" to test each project after its upgrade.</comment>');
            }

            $this->reporter->renderUnusualTargets($output, $projects, $targets);
        }

        $original = $openPr ? [] : $this->currentBranches($projects);
        $progress = $json ? null : new UpdateProgress($output, $this->reporter);
        $start    = microtime(true);
        $results  = $this->orchestrator->run(
            $projects,
            parallel: $parallel,
            autoBranchName: $branch,
            timeout: $config->timeout,
            listener: $progress,
            checks: $checks,
            trackFiles: $commit,
            worktree: $openPr,
            base: $base,
            requires: $requires,
        );
        $progress?->clear();

        $results = array_map(static fn (UpdateResult $result) => $result->with(
            packages: [$package],
            upgrade: ['package' => $package, 'from' => $from[$result->project->path] ?? '', 'to' => $to, 'checks' => $checks],
        ), $results);

        if ($commit) {
            $results = $this->commit($output, $results, $config->timeout, $json);
        }

        if ($openPr) {
            $results = $this->openPullRequests($output, $results, $config->timeout, $json);
        } else {
            $results = $this->leaveEmptyBranches($output, $json, $results, $branch, $original);
        }

        $results = array_map(
            static fn (UpdateResult $result) => $result->with(base: $targets[$result->project->path]['base'] ?? null),
            $results,
        );

        return $this->finish($output, $json, $skipped, $results, microtime(true) - $start, null, $package);
    }

    /**
     * The constraint to require: --to, or the latest major version, such as ^4.0, or ^0.5 below 1.0.
     */
    private function resolveTarget(InputInterface $input, string $package, ?string $latest): string
    {
        $to = $input->getOption('to');

        if ($to !== null) {
            try {
                (new VersionParser())->parseConstraints((string) $to);
            } catch (\UnexpectedValueException) {
                throw OrchardException::invalidConfig(sprintf('--to must be a Composer constraint such as ^4.0, got "%s"', $to));
            }

            return trim((string) $to);
        }

        if ($latest === null) {
            throw OrchardException::invalidConfig(sprintf('Could not find the latest version of %s. Choose one with --to, such as --to=^4.0', $package));
        }

        $major = PackageUsage::major($latest);

        return '^' . (str_contains($major, '.') ? $major : $major . '.0');
    }

    /**
     * Which projects to upgrade, and the others as skipped results.
     *
     * @param list<PackageUsage> $usages
     * @param bool               $inPlace In the project folder, which needs a clean repository, rather than in a copy
     * @return array{list<PackageUsage>, list<UpdateResult>}
     */
    private function plan(array $usages, string $to, ?string $latest, bool $inPlace): array
    {
        $planned = [];
        $skipped = [];
        $parser  = new VersionParser();
        // The newest version that the new constraint allows. Without one, only lower bounds can be compared.
        $newest  = $latest !== null && Semver::satisfies(PackageUsage::normalise($latest), $to) ? PackageUsage::normalise($latest) : null;

        foreach ($usages as $usage) {
            $constraint = (string) $usage->constraint;
            $reason     = match (true) {
                !$usage->isDirect()                  => 'Only another package requires it',
                !$this->parses($parser, $constraint) => sprintf('Requires %s, which Orchard cannot read', $constraint),
                $newest !== null                     => $usage->allows($newest) ? sprintf('Already allows %s', $latest) : null,
                version_compare($this->lowerBound($parser, $constraint), $this->lowerBound($parser, $to), '>=')
                                                     => sprintf('Already requires %s', $constraint),
                default                              => null,
            };

            // Only those that would be upgraded
            $reason ??= match (true) {
                !$usage->project->isGitRepo              => UpdateOrchestrator::SKIP_REASON_NO_REPO,
                $inPlace && !$usage->project->isGitClean => UpdateOrchestrator::SKIP_REASON_DIRTY,
                default                                  => null,
            };

            if ($reason !== null) {
                $skipped[] = UpdateResult::skipped($usage->project, $reason);
            } else {
                $planned[] = $usage;
            }
        }

        return [$planned, $skipped];
    }

    private function lowerBound(VersionParser $parser, string $constraint): string
    {
        try {
            return $parser->parseConstraints($constraint)->getLowerBound()->getVersion();
        } catch (\Throwable) {
            return '0';
        }
    }

    private function parses(VersionParser $parser, string $constraint): bool
    {
        try {
            $parser->parseConstraints($constraint);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param list<PackageUsage>  $planned
     * @param list<UpdateResult> $skipped
     */
    private function renderPlan(OutputInterface $output, string $package, string $to, ?string $latest, array $planned, array $skipped): void
    {
        $output->writeln(sprintf('<info>' . Logo::NAME . ' – upgrade %s to %s</info>%s', $package, $to, $latest !== null ? ', latest ' . $latest : ''));
        $output->writeln('');

        if ($planned !== []) {
            $table = new Table($output);
            $table->setStyle((new TableStyle())->setHorizontalBorderChars('')->setVerticalBorderChars('')->setDefaultCrossingChar('')->setCellRowContentFormat('%s   ')->setCellHeaderFormat('<fg=gray>%s</>'));
            $table->setHeaders(['Project', 'Requires', 'Installed', 'Will require']);

            foreach ($planned as $usage) {
                $table->addRow([
                    $usage->project->name,
                    $usage->constraint . ($usage->dev ? ' <fg=gray>(dev)</>' : ''),
                    $usage->installed ?? '<fg=gray>not installed</>',
                    $to,
                ]);
            }

            $table->render();
            $output->writeln('');
        }

        foreach ($skipped as $result) {
            $this->reporter->renderUpdateResult($output, $result);
        }

        if ($skipped !== []) {
            $output->writeln('');
        }
    }

    /**
     * @param list<UpdateResult> $skipped
     * @param list<UpdateResult> $results
     */
    private function finish(OutputInterface $output, bool $json, array $skipped, array $results, float $elapsed, ?string $message, ?string $package = null): int
    {
        $all = [...$results, ...$skipped];

        if ($json) {
            $this->reporter->renderUpdateJson($output, $all, $elapsed);

            return $this->orchestrator->hasFailed($all) ? Command::FAILURE : Command::SUCCESS;
        }

        if ($message !== null) {
            $output->writeln(sprintf('<comment>%s</comment>', $message));
        }

        if ($results !== []) {
            $this->reporter->renderUpdateSummary($output, $results, $elapsed);

            if ($package !== null && array_filter($results, static fn (UpdateResult $result) => $result->status->value === 'success') !== []) {
                $output->writeln(sprintf('A new major version can need changes to your code even when the checks pass. Read the upgrade guide of %s before merging.', $package));

                if ($package === 'laravel/framework') {
                    $output->writeln('For Laravel itself, Laravel Shift (https://laravelshift.com) can make many of those changes for you.');
                }
            }
        }

        return $this->orchestrator->hasFailed($all) ? Command::FAILURE : Command::SUCCESS;
    }

    private function nothing(OutputInterface $output, bool $json, string $message): int
    {
        return $this->finish($output, $json, [], [], 0.0, $message);
    }

    /**
     * Named after the package and constraint, under the update prefix, so that the dashboards show it as waiting.
     */
    private function branchName(Config $config, string $package, string $to): string
    {
        $slug = trim((string) preg_replace('~[^a-z0-9.]+~', '-', strtolower($package . '-' . $to)), '-.');

        return $config->updateBranch() . '-' . preg_replace('~\.{2,}~', '.', $slug);
    }

    /**
     * The branch that each project's repository is on, before the upgrade branch is created.
     *
     * @param list<Project> $projects
     * @return array<string, string> By project path
     */
    private function currentBranches(array $projects): array
    {
        $branches = [];

        foreach ($projects as $project) {
            $process = new Process(['git', 'branch', '--show-current'], $project->path);
            $process->run();
            $branches[$project->path] = trim($process->getOutput());
        }

        return array_filter($branches, static fn (string $branch) => $branch !== '');
    }

    /**
     * After a failure that left nothing to look at, go back to the original branch and delete the empty one.
     * When checks failed, the changes stay on the upgrade branch.
     *
     * @param list<UpdateResult>    $results
     * @param array<string, string> $original From currentBranches()
     * @return list<UpdateResult>
     */
    private function leaveEmptyBranches(OutputInterface $output, bool $json, array $results, string $branch, array $original): array
    {
        foreach ($results as $index => $result) {
            $path = $result->project->path;
            $back = $original[$path] ?? null;

            if ($result->status->value !== 'failed' || $result->branch !== $branch || $back === null || $back === $branch) {
                continue;
            }

            $git = static function (string ...$arguments) use ($path): ?string {
                $process = new Process(['git', ...$arguments], $path);
                $process->run();

                return $process->isSuccessful() ? trim($process->getOutput()) : null;
            };

            // Another project in the same repository may have used the branch
            if ($git('branch', '--show-current') !== $branch || $git('status', '--porcelain') !== '' || $git('rev-list', '--count', $back . '..' . $branch) !== '0') {
                continue;
            }

            if ($git('checkout', '--quiet', $back) !== null && $git('branch', '--quiet', '--delete', $branch) !== null) {
                $results[$index] = $result->with(branch: null);

                if (!$json) {
                    $output->writeln(sprintf('  <comment>↩</comment> <options=bold>%s</> — back on %s, without the empty upgrade branch', $result->project->name, $back));
                }
            }
        }

        return $results;
    }

    /**
     * @param list<UpdateResult> $results
     * @return list<UpdateResult>
     */
    private function commit(OutputInterface $output, array $results, int $timeout, bool $json): array
    {
        foreach ($results as $index => $result) {
            $committed = $results[$index] = $this->publisher->commit($result, $timeout);

            if ($json || $committed === $result) {
                continue;
            }

            if ($committed->commit !== null) {
                $this->reporter->renderPublished($output, $committed, 'committed ' . $committed->commit);
                $this->reporter->renderOtherFiles($output, $committed);
            } else {
                $this->reporter->renderUpdateResult($output, $committed);
            }
        }

        return $results;
    }

    /**
     * @param list<UpdateResult> $results
     * @return list<UpdateResult>
     */
    private function openPullRequests(OutputInterface $output, array $results, int $timeout, bool $json): array
    {
        $published = $this->publisher->openPullRequests($results, $timeout);

        foreach ($json ? [] : $published as $index => $result) {
            if ($result->pullRequest !== null) {
                $this->reporter->renderPublished($output, $result, $result->pullRequest);
            } elseif ($result->status !== $results[$index]->status) {
                $this->reporter->renderUpdateResult($output, $result);
            }
        }

        return $published;
    }

    /**
     * @return list<string>
     */
    private function resolveChecks(InputInterface $input, Config $config): array
    {
        $checks = $input->getOption('check');

        if ($input->getOption('no-checks')) {
            return $checks === []
                ? []
                : throw OrchardException::invalidConfig('--check cannot be combined with --no-checks');
        }

        if (in_array('', array_map('trim', $checks), true)) {
            throw OrchardException::invalidConfig('--check must be a command');
        }

        return $checks !== [] ? $checks : $config->checks;
    }

    private function resolveParallel(InputInterface $input, Config $config): int
    {
        $value = $input->getOption('parallel');

        if ($value === null) {
            return $config->parallel;
        }

        $parallel = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $parallel !== false ? $parallel : throw OrchardException::invalidConfig('--parallel must be a whole number of 1 or more');
    }

    private function resolveBase(InputInterface $input, bool $openPr): ?string
    {
        $base = $input->getOption('base');

        if ($base === null) {
            return null;
        }

        if (!$openPr) {
            throw OrchardException::invalidConfig('--base only works with --pull-request');
        }

        if (!is_string($base) || preg_match('~^(?!-)(?!.*\.\.)[A-Za-z0-9._/-]+(?<![./])$~', $base) !== 1) {
            throw OrchardException::invalidConfig(sprintf('--base must be a branch name, got "%s"', $base));
        }

        return $base;
    }

    /**
     * Whether someone is there to answer.
     */
    private function isTerminal(OutputInterface $output): bool
    {
        return !getenv('CI')
            && defined('STDIN') && stream_isatty(STDIN)
            && $output instanceof StreamOutput && stream_isatty($output->getStream());
    }

    private function createPrompter(InputInterface $input, OutputInterface $output): Prompter
    {
        return TerminalPrompter::isSupported($output) ? new TerminalPrompter() : new TextPrompter($input, $output);
    }
}
