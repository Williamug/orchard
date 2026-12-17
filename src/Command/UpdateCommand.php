<?php

declare(strict_types=1);

namespace Orchard\Command;

use Orchard\DTO\Config;
use Orchard\DTO\Project;
use Orchard\DTO\UpdateResult;
use Orchard\DTO\UpdateStatus;
use Orchard\Exception\OrchardException;
use Orchard\Service\AdvisoryBlock;
use Orchard\Service\ConfigLoader;
use Orchard\Service\GitPublisher;
use Orchard\Service\NpmAuditRunner;
use Orchard\Service\NpmUpdater;
use Orchard\Service\ProjectScanner;
use Orchard\Service\Prompter;
use Orchard\Service\Reporter;
use Orchard\Service\TerminalPrompter;
use Orchard\Service\TextPrompter;
use Orchard\Service\UpdateOrchestrator;
use Orchard\Service\UpdatePlanner;
use Orchard\Service\UpdateProgress;
use Orchard\Service\WorktreeManager;
use Orchard\Ui\Logo;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

#[AsCommand(
    name: 'update',
    description: 'Run composer update across all detected Laravel projects.',
)]
class UpdateCommand extends ProjectCommand
{
    private const COMPOSER = 'composer';
    private const NPM      = 'npm';

    private const SKIP_REASON_NO_PACKAGE_LOCK = 'NO_PACKAGE_LOCK';
    private const SKIP_REASON_NOT_VULNERABLE  = 'NOT_VULNERABLE';
    private const FAIL_REASON_AUDIT           = 'AUDIT_FAILED';

    public function __construct(
        ConfigLoader $configLoader,
        ProjectScanner $scanner,
        Reporter $reporter,
        private readonly UpdateOrchestrator $orchestrator,
        private readonly UpdatePlanner $planner,
        private readonly GitPublisher $publisher,
        private readonly WorktreeManager $worktrees,
        private readonly NpmUpdater $npmUpdater = new NpmUpdater(),
        private readonly NpmAuditRunner $npmAudit = new NpmAuditRunner(),
    ) {
        parent::__construct($configLoader, $scanner, $reporter);
    }

    protected function configure(): void
    {
        parent::configure();

        $this
            ->addOption('parallel', null, InputOption::VALUE_REQUIRED, 'Run N projects in parallel (default: 2)')
            ->addOption('auto-branch', null, InputOption::VALUE_NONE, 'Create a git branch before updating')
            ->addOption('branch-prefix', null, InputOption::VALUE_REQUIRED, 'Prefix for auto-created branches')
            ->addOption('commit', null, InputOption::VALUE_NONE, 'Commit each successful update')
            ->addOption('pull-request', null, InputOption::VALUE_NONE, 'Commit to a new branch, push it and open a pull request on GitHub')
            ->addOption('base', null, InputOption::VALUE_REQUIRED, 'Branch for the pull request, instead of the one that is checked out')
            ->addOption('interactive', 'i', InputOption::VALUE_NONE, 'Choose and confirm updates step by step (default in a terminal)')
            ->addOption('package', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Update only this package and its dependencies, such as laravel/framework or "filament/*"')
            ->addOption('security', null, InputOption::VALUE_NONE, 'Update only packages with known vulnerabilities')
            ->addOption('allow-vulnerable', null, InputOption::VALUE_NONE, 'Where every version that composer.json allows has known vulnerabilities, install the newest one instead of failing')
            ->addOption('npm', null, InputOption::VALUE_NEGATABLE, 'Also update JavaScript packages with npm, after Composer (overrides config)')
            ->addOption('only', null, InputOption::VALUE_REQUIRED, 'Update only composer or only npm packages')
            ->addOption('check', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Command that must succeed after each update, such as "php artisan test" (overrides config)')
            ->addOption('no-checks', null, InputOption::VALUE_NONE, 'Do not run the configured checks')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Simulate updates without running composer');
    }

    protected function changesProjects(): bool
    {
        return true;
    }

    protected function handle(InputInterface $input, OutputInterface $output, Config $config, bool $json): int
    {
        try {
            return $this->update($input, $output, $config, $json);
        } finally {
            // Copies are normally removed when their pull request is opened
            $this->worktrees->closeAll();
        }
    }

    private function update(InputInterface $input, OutputInterface $output, Config $config, bool $json): int
    {
        $interactive = (bool) $input->getOption('interactive');

        if ($interactive && ($json || !$input->isInteractive())) {
            throw OrchardException::invalidConfig('--interactive cannot be combined with --json or --no-interaction');
        }

        $dryRun     = (bool) $input->getOption('dry-run');
        $security   = (bool) $input->getOption('security');
        $patterns   = $this->resolvePackages($input);
        $checks     = $this->resolveChecks($input, $config);
        $parallel   = $this->resolveParallel($input, $config);
        $autoBranch = $this->resolveAutoBranch($input, $config);
        $openPr     = (bool) $input->getOption('pull-request');
        $base       = $this->resolveBase($input, $openPr);
        $commit     = $openPr || $input->getOption('commit');
        $projects   = $this->findProjects($input, $config);

        [$composer, $npmChoice] = $this->resolveManagers($input, $patterns);

        if ($projects === [] && !$json) {
            $output->writeln(Reporter::NOTHING_FOUND);
            return Command::SUCCESS;
        }

        if ($openPr && !$dryRun) {
            $this->publisher->assertCanOpenPullRequests();
        }

        // A dry run is already a preview, so it only asks when told to
        $interactive = $interactive || (!$json && !$dryRun && $input->isInteractive() && $this->isTerminal($output));
        $prompter    = $interactive ? $this->createPrompter($input, $output) : null;

        if ($prompter !== null) {
            $projects = $prompter->selectProjects($projects);

            if ($projects === []) {
                $output->writeln('<comment>No projects selected. Aborting.</comment>');
                return Command::SUCCESS;
            }
        }

        if ($npmChoice === null) {
            $managers = $this->chooseManagers($projects, $prompter, $config, $output, $json);

            if ($managers === null) {
                $output->writeln('<comment>Nothing chosen to update. Aborting.</comment>');
                return Command::SUCCESS;
            }

            [$composer, $npmChoice] = $managers;
        }

        $npm = $npmChoice ? ($security ? NpmUpdater::FIX : NpmUpdater::UPDATE) : null;

        if ($security && !$json) {
            $output->writeln(sprintf('<comment>Checking %d project(s) for known vulnerabilities…</comment>', count($projects)));
        }

        $order   = array_flip(array_column($projects, 'path'));
        $preview = $prompter !== null && !$dryRun;

        [$projects, $packages, $excluded, $npmOnly] = $composer
            ? $this->plan($projects, $patterns, $security, $config->timeout, $npm)
            : $this->planNpmOnly($projects, $security, $config->timeout);

        $targets = $openPr ? $this->publisher->targets($projects, $config->timeout, $base) : [];

        if ($preview) {
            $results  = $this->orchestrator->run(
                $projects,
                dryRun: true,
                autoBranchName: $autoBranch,
                packages: $packages,
                worktree: $openPr,
                base: $base,
                npm: $npm,
                npmOnly: $npmOnly,
            );
            $projects = $this->updatable($results);

            $this->reporter->renderUpdatePreview($output, $this->sort([...$excluded, ...$results], $order), $autoBranch, $targets);

            if ($npm !== null) {
                $output->writeln(sprintf('    <comment>%s</comment>', $this->describeNpm($npm, $composer)));
                $output->writeln('');
            }

            $blocked  = array_filter($results, static fn (UpdateResult $r) => $r->reason !== UpdateResult::DRY_RUN);
            $excluded = [...$excluded, ...$blocked];

            if ($projects === []) {
                $output->writeln('<comment>Nothing to update.</comment>');
                return $this->orchestrator->hasFailed($excluded) ? Command::FAILURE : Command::SUCCESS;
            }

            $question = sprintf('Update %d project(s)%s?', count($projects), match (true) {
                $openPr => ', commit and open pull requests',
                $commit => ' and commit',
                default => '',
            });

            if (!$prompter->confirm($question, true)) {
                $output->writeln('<comment>Cancelled. Nothing was updated.</comment>');
                return Command::SUCCESS;
            }

            $output->writeln('');
        }

        if (!$json) {
            $this->renderHeader($output, count($projects), $dryRun, $parallel, $autoBranch, $npm, $composer);

            // The preview has already shown these
            if (!$preview) {
                $this->reporter->renderUnusualTargets($output, $projects, $targets);

                foreach ($excluded as $result) {
                    $this->reporter->renderUpdateResult($output, $result);
                }
            }
        }

        $elapsed = 0.0;
        $allow   = (bool) $input->getOption('allow-vulnerable');
        $update  = function (array $projects, bool $allowVulnerable = false) use (
            $output, $json, $dryRun, $parallel, $autoBranch, $config, $packages, $checks, $commit, $openPr, $base, $npm, $npmOnly, $security, $allow, &$elapsed,
        ): array {
            $progress = $json ? null : new UpdateProgress($output, $this->reporter);
            $start    = microtime(true);
            $results  = $this->orchestrator->run(
                $projects,
                dryRun: $dryRun,
                parallel: $parallel,
                autoBranchName: $autoBranch,
                timeout: $config->timeout,
                listener: $progress,
                packages: $packages,
                checks: $checks,
                trackFiles: $commit,
                worktree: $openPr,
                base: $base,
                npm: $npm,
                npmOnly: $npmOnly,
                onlyFixable: $security,
                allowVulnerable: $allow || $allowVulnerable,
            );
            $elapsed += microtime(true) - $start;
            $progress?->clear();

            foreach ($results as $index => $result) {
                if ($result->allowedVulnerable && $result->status === UpdateStatus::SUCCESS) {
                    $results[$index] = $this->planner->compare($result, $config->timeout);

                    if (!$json && $results[$index]->vulnerabilities !== null) {
                        $this->reporter->renderVulnerabilities($output, $results[$index]);
                    }
                }
            }

            return $commit ? $this->commit($output, $results, $config->timeout, $json) : $results;
        };

        $results = $update($projects);

        if ($prompter !== null) {
            $results = $this->retryFailed($prompter, $output, $results, $autoBranch, $openPr, $base, $update);
        }

        // Looks for Composer's vulnerabilities, which nobody asked to fix when it did not run
        if ($security && $composer) {
            $results = $this->verify($output, $results, $config->timeout, $json);
        }

        if ($openPr && !$dryRun) {
            $results = $this->openPullRequests($output, $results, $config->timeout, $json);
        }

        $results = array_map(
            static fn (UpdateResult $r) => $r->with(base: $targets[$r->project->path]['base'] ?? null),
            $this->sort([...$excluded, ...$results], $order),
        );

        if ($json) {
            $this->reporter->renderUpdateJson($output, $results, $elapsed, $checks);
        } else {
            $this->reporter->renderUpdateSummary($output, $results, $elapsed);
        }

        $hasWarnings = array_filter(array_column($results, 'warning')) !== [];

        return $hasWarnings || $this->orchestrator->hasFailed($results) ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Whether someone is there to answer. CI can provide a terminal too, but nobody is watching it.
     */
    private function isTerminal(OutputInterface $output): bool
    {
        return !getenv('CI')
            && defined('STDIN') && stream_isatty(STDIN)
            && $output instanceof StreamOutput && stream_isatty($output->getStream());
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
     * Look for vulnerabilities that a security update could not fix.
     *
     * @param list<UpdateResult> $results
     * @return list<UpdateResult>
     */
    private function verify(OutputInterface $output, array $results, int $timeout, bool $json): array
    {
        foreach ($results as $index => $result) {
            if ($result->status !== UpdateStatus::SUCCESS) {
                continue;
            }

            $results[$index] = $this->planner->verify($result, $timeout);

            if ($results[$index]->warning !== null && !$json) {
                $this->reporter->renderUpdateWarning($output, $results[$index]);
            }
        }

        return $results;
    }

    /**
     * Work out what a targeted update applies to. Without a target, every project is updated fully.
     *
     * @param list<Project> $projects
     * @param list<string>  $patterns
     * @param string|null   $npm NpmUpdater::FIX or NpmUpdater::UPDATE, if npm packages are updated too
     * @return array{list<Project>, array<string, list<string>>, list<UpdateResult>, list<string>}
     *     Projects to update, their packages by project path, the results of the other projects,
     *     and the paths of projects where only npm has something to fix
     */
    private function plan(array $projects, array $patterns, bool $security, int $timeout, ?string $npm = null): array
    {
        if (!$security && $patterns === []) {
            return [$projects, [], [], []];
        }

        $included = [];
        $packages = [];
        $excluded = [];
        $npmOnly  = [];

        foreach ($projects as $project) {
            $plan = $security
                ? $this->planner->vulnerable($project, $timeout)
                : $this->planner->matching($project, $patterns);

            // Composer has nothing to fix, but npm may have
            if ($plan instanceof UpdateResult && $npm !== null && $plan->status === UpdateStatus::SKIPPED && $this->npmAudit->applies($project)) {
                $audit = $this->npmAudit->check($project, $timeout);

                if ($audit->findings !== []) {
                    $plan      = [];
                    $npmOnly[] = $project->path;
                }
            }

            if ($plan instanceof UpdateResult) {
                $excluded[] = $plan;
            } else {
                $included[] = $project;

                if ($plan !== []) {
                    $packages[$project->path] = $plan;
                }
            }
        }

        return [$included, $packages, $excluded, $npmOnly];
    }

    private function describeNpm(string $npm, bool $composer): string
    {
        return sprintf(
            $composer ? 'then "%s" in projects with a package-lock.json' : 'only npm packages, with "%s"',
            NpmUpdater::command($npm),
        );
    }

    /**
     * Plan an update of npm packages alone. Composer does not run.
     *
     * @param list<Project> $projects
     * @return array{list<Project>, array<string, list<string>>, list<UpdateResult>, list<string>}
     */
    private function planNpmOnly(array $projects, bool $security, int $timeout): array
    {
        $included = [];
        $excluded = [];

        foreach ($projects as $project) {
            if (!$this->npmUpdater->applies($project->path)) {
                $excluded[] = UpdateResult::skipped($project, self::SKIP_REASON_NO_PACKAGE_LOCK);
                continue;
            }

            $audit = $security ? $this->npmAudit->check($project, $timeout) : null;

            if ($audit?->error !== null) {
                $excluded[] = UpdateResult::failed($project, self::FAIL_REASON_AUDIT, errorOutput: $audit->error);
            } elseif ($audit !== null && $audit->findings === []) {
                $excluded[] = UpdateResult::skipped($project, self::SKIP_REASON_NOT_VULNERABLE);
            } else {
                $included[] = $project;
            }
        }

        return [$included, [], $excluded, array_column($included, 'path')];
    }

    /**
     * Which package managers the options ask for.
     *
     * @param list<string> $patterns
     * @return array{bool, bool|null} Whether Composer runs, and whether npm does. Null if nothing says.
     */
    private function resolveManagers(InputInterface $input, array $patterns): array
    {
        $only = $input->getOption('only');
        $npm  = $input->getOption('npm');

        if ($only !== null && !in_array($only, [self::COMPOSER, self::NPM], true)) {
            throw OrchardException::invalidConfig('--only must be composer or npm');
        }

        if ($only !== null && $npm !== null && ($only === self::NPM) !== $npm) {
            throw OrchardException::invalidConfig(sprintf('--only=%s cannot be combined with --%snpm', $only, $npm ? '' : 'no-'));
        }

        $wantsNpm = $only === self::NPM || $npm === true;

        // The package names are Composer's
        if ($patterns !== [] && $wantsNpm) {
            throw OrchardException::invalidConfig(sprintf('--package cannot be combined with %s', $only === self::NPM ? '--only=npm' : '--npm'));
        }

        if ($wantsNpm && !$this->npmUpdater->isAvailable()) {
            throw OrchardException::invalidConfig(sprintf('%s needs npm, which is not installed', $only === self::NPM ? '--only=npm' : '--npm'));
        }

        return match (true) {
            $only !== null    => [$only === self::COMPOSER, $only === self::NPM],
            $npm !== null     => [true, $npm],
            $patterns !== []  => [true, false],
            default           => [true, null],
        };
    }

    /**
     * Decide about npm when no option did: ask in a terminal, and follow the setting otherwise.
     *
     * @param list<Project> $projects
     * @return array{bool, bool}|null Whether Composer and npm run, or null if the user chose nothing
     */
    private function chooseManagers(array $projects, ?Prompter $prompter, Config $config, OutputInterface $output, bool $json): ?array
    {
        $npmProjects = count(array_filter($projects, fn (Project $project) => $this->npmUpdater->applies($project->path)));

        if ($npmProjects === 0 || (!$config->npm && $prompter === null)) {
            return [true, false];
        }

        if (!$this->npmUpdater->isAvailable()) {
            if ($config->npm && !$json) {
                $output->writeln('<comment>npm is not installed, so JavaScript packages are not updated.</comment>');
            }

            return [true, false];
        }

        if ($prompter === null) {
            return [true, true];
        }

        $managers = $prompter->selectPackageManagers($npmProjects, count($projects));

        return $managers === [] ? null : [in_array(self::COMPOSER, $managers, true), in_array(self::NPM, $managers, true)];
    }

    /**
     * @param list<UpdateResult> $results
     * @param array<string, int> $order Position by project path
     * @return list<UpdateResult>
     */
    private function sort(array $results, array $order): array
    {
        usort($results, static fn (UpdateResult $a, UpdateResult $b) => $order[$a->project->path] <=> $order[$b->project->path]);

        return $results;
    }

    private function createPrompter(InputInterface $input, OutputInterface $output): Prompter
    {
        return TerminalPrompter::isSupported($output) ? new TerminalPrompter() : new TextPrompter($input, $output);
    }

    private function renderHeader(OutputInterface $output, int $count, bool $dryRun, int $parallel, ?string $autoBranch, ?string $npm = null, bool $composer = true): void
    {
        $output->writeln(sprintf(
            '<info>' . Logo::NAME . ' – updating %d project(s)%s%s</info>',
            $count,
            $dryRun ? ' <comment>[dry-run]</comment>' : '',
            $parallel > 1
                ? sprintf(' <comment>[parallel: %d (max: %d)]</comment>', $parallel, $this->orchestrator->getMaxParallel())
                : '',
        ));

        if ($autoBranch !== null) {
            $output->writeln(sprintf(
                '   <comment>%s: %s</comment>',
                $dryRun ? 'Auto-branch (would create)' : 'Auto-branch enabled',
                $autoBranch,
            ));
        }

        if ($npm !== null) {
            $output->writeln(sprintf('   <comment>%s</comment>', ucfirst($this->describeNpm($npm, $composer))));
        }

        $output->writeln('');
    }

    /**
     * Offer to run failed updates again, until none are left or the user declines.
     *
     * @param list<UpdateResult> $results
     * @param \Closure(list<Project>, bool=): list<UpdateResult> $update The second argument allows vulnerable versions
     * @return list<UpdateResult> The latest result of every project
     */
    private function retryFailed(
        Prompter $prompter,
        OutputInterface $output,
        array $results,
        ?string $autoBranch,
        bool $openPr,
        ?string $base,
        \Closure $update,
    ): array {
        $hasAsked = false;

        while (true) {
            $failed = array_filter($results, static fn (UpdateResult $r) => $r->status === UpdateStatus::FAILED);

            if ($failed === []) {
                return $results;
            }

            // A failed update can leave changes behind, and those must be looked at first
            $preview   = $this->orchestrator->run(
                array_column($failed, 'project'),
                dryRun: true,
                autoBranchName: $autoBranch,
                worktree: $openPr,
                base: $base,
            );
            $retryable = $this->updatable($preview);

            $output->writeln('');

            if (count($retryable) < count($failed)) {
                $output->writeln(sprintf(
                    '<comment>%d failed project(s) cannot be retried, because they need your attention first.</comment>',
                    count($failed) - count($retryable),
                ));
            }

            // Trying the same again can't help these
            $paths   = array_column(array_column(array_filter($failed, static fn (UpdateResult $r) => $r->reason === AdvisoryBlock::REASON), 'project'), 'path');
            $blocked = array_values(array_filter($retryable, static fn (Project $project) => in_array($project->path, $paths, true)));
            $others  = array_values(array_filter($retryable, static fn (Project $project) => !in_array($project->path, $paths, true)));
            $allow   = $blocked !== [] && !$hasAsked && $prompter->confirm(sprintf(
                'Install the newest versions that composer.json allows in %d blocked project(s), although they have known vulnerabilities?',
                count($blocked),
            ), false);
            $hasAsked = $hasAsked || $blocked !== [];

            if (!$allow && ($others === [] || !$prompter->confirm(sprintf('Retry %d failed project(s)?', count($others)), false))) {
                return $results;
            }

            $output->writeln('');

            foreach ($allow ? $update($blocked, true) : $update($others) as $result) {
                foreach ($results as $index => $previous) {
                    if ($previous->project === $result->project) {
                        $results[$index] = $result;
                    }
                }
            }
        }
    }

    /**
     * @param list<UpdateResult> $preview Results of a dry run
     * @return list<Project>
     */
    private function updatable(array $preview): array
    {
        return array_column(
            array_filter($preview, static fn (UpdateResult $r) => $r->reason === UpdateResult::DRY_RUN),
            'project',
        );
    }

    /**
     * @return list<string>
     */
    private function resolvePackages(InputInterface $input): array
    {
        $packages = $input->getOption('package');

        if ($packages !== [] && $input->getOption('security')) {
            throw OrchardException::invalidConfig('--package cannot be combined with --security');
        }

        foreach ($packages as $package) {
            // Also keeps version constraints and options from reaching Composer
            if (preg_match('~^[a-z0-9*][a-z0-9_.*-]*/[a-z0-9_.*-]+$~iD', $package) !== 1) {
                throw OrchardException::invalidConfig(sprintf('--package must be a name like vendor/package, got "%s"', $package));
            }
        }

        return $packages;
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
        $cliValue = $input->getOption('parallel');

        if ($cliValue === null) {
            return $config->parallel;
        }

        $value = filter_var($cliValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $value !== false
            ? $value
            : throw OrchardException::invalidConfig('--parallel must be a whole number of 1 or more');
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

        // A name that git could take for an option or a range is refused
        if (!is_string($base) || preg_match('~^(?!-)(?!.*\.\.)[A-Za-z0-9._/-]+(?<![./])$~', $base) !== 1) {
            throw OrchardException::invalidConfig(sprintf('--base must be a branch name, got "%s"', $base));
        }

        return $base;
    }

    private function resolveAutoBranch(InputInterface $input, Config $config): ?string
    {
        if (!$input->getOption('auto-branch') && !$input->getOption('pull-request') && !$config->autoBranch) {
            return null;
        }

        return $config->updateBranch($input->getOption('branch-prefix'));
    }
}
