<?php

declare(strict_types=1);

namespace Orchard\Command;

use Orchard\DTO\Config;
use Orchard\DTO\Project;
use Orchard\DTO\UpdateResult;
use Orchard\DTO\UpdateStatus;
use Orchard\Exception\OrchardException;
use Orchard\Service\ConfigLoader;
use Orchard\Service\ProjectScanner;
use Orchard\Service\Prompter;
use Orchard\Service\Reporter;
use Orchard\Service\TerminalPrompter;
use Orchard\Service\TextPrompter;
use Orchard\Service\UpdateOrchestrator;
use Orchard\Service\UpdateProgress;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'update',
    description: 'Run composer update across all detected Laravel projects.',
)]
class UpdateCommand extends ProjectCommand
{
    public function __construct(
        ConfigLoader $configLoader,
        ProjectScanner $scanner,
        Reporter $reporter,
        private readonly UpdateOrchestrator $orchestrator,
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
            ->addOption('interactive', 'i', InputOption::VALUE_NONE, 'Select projects interactively')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Simulate updates without running composer');
    }

    protected function handle(InputInterface $input, OutputInterface $output, Config $config, bool $json): int
    {
        $interactive = (bool) $input->getOption('interactive');

        if ($interactive && ($json || !$input->isInteractive())) {
            throw OrchardException::invalidConfig('--interactive cannot be combined with --json or --no-interaction');
        }

        $dryRun     = (bool) $input->getOption('dry-run');
        $parallel   = $this->resolveParallel($input, $config);
        $autoBranch = $this->resolveAutoBranch($input, $config);
        $projects   = $this->findProjects($input, $config);

        if ($projects === [] && !$json) {
            $output->writeln('<comment>No Laravel projects found.</comment>');
            return Command::SUCCESS;
        }

        $skipped  = [];
        $prompter = $interactive ? $this->createPrompter($input, $output) : null;

        if ($prompter !== null) {
            $projects = $prompter->selectProjects($projects);

            if ($projects === []) {
                $output->writeln('<comment>No projects selected. Aborting.</comment>');
                return Command::SUCCESS;
            }

            if (!$dryRun) {
                $preview  = $this->orchestrator->run($projects, dryRun: true, autoBranchName: $autoBranch);
                $projects = $this->updatable($preview);
                $skipped  = array_filter($preview, static fn (UpdateResult $r) => $r->reason !== UpdateResult::DRY_RUN);

                $this->reporter->renderUpdatePreview($output, $preview, $autoBranch);

                if ($projects === []) {
                    $output->writeln('<comment>Nothing to update.</comment>');
                    return Command::SUCCESS;
                }

                if (!$prompter->confirm(sprintf('Update %d project(s)?', count($projects)), true)) {
                    $output->writeln('<comment>Cancelled. Nothing was updated.</comment>');
                    return Command::SUCCESS;
                }

                $output->writeln('');
            }
        }

        if (!$json) {
            $this->renderHeader($output, count($projects), $dryRun, $parallel, $autoBranch);
        }

        $elapsed = 0.0;
        $update  = function (array $projects) use ($output, $json, $dryRun, $parallel, $autoBranch, $config, &$elapsed): array {
            $progress = $json ? null : new UpdateProgress($output, $this->reporter);
            $start    = microtime(true);
            $results  = $this->orchestrator->run(
                $projects,
                dryRun: $dryRun,
                parallel: $parallel,
                autoBranchName: $autoBranch,
                timeout: $config->timeout,
                listener: $progress,
            );
            $elapsed += microtime(true) - $start;
            $progress?->clear();

            return $results;
        };

        $results = $update($projects);

        if ($prompter !== null) {
            $results = [...$skipped, ...$this->retryFailed($prompter, $output, $results, $autoBranch, $update)];
        }

        if ($json) {
            $this->reporter->renderUpdateJson($output, $results, $elapsed);
        } else {
            $this->reporter->renderUpdateSummary($output, $results, $elapsed);
        }

        return $this->orchestrator->hasFailed($results) ? Command::FAILURE : Command::SUCCESS;
    }

    private function createPrompter(InputInterface $input, OutputInterface $output): Prompter
    {
        return TerminalPrompter::isSupported($output) ? new TerminalPrompter() : new TextPrompter($input, $output);
    }

    private function renderHeader(OutputInterface $output, int $count, bool $dryRun, int $parallel, ?string $autoBranch): void
    {
        $output->writeln(sprintf(
            '<info>🍃 Orchard – updating %d project(s)%s%s</info>',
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

        $output->writeln('');
    }

    /**
     * Offer to run failed updates again, until none are left or the user declines.
     *
     * @param list<UpdateResult> $results
     * @param \Closure(list<Project>): list<UpdateResult> $update
     * @return list<UpdateResult> The latest result of every project
     */
    private function retryFailed(
        Prompter $prompter,
        OutputInterface $output,
        array $results,
        ?string $autoBranch,
        \Closure $update,
    ): array {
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
            );
            $retryable = $this->updatable($preview);

            $output->writeln('');

            if (count($retryable) < count($failed)) {
                $output->writeln(sprintf(
                    '<comment>%d failed project(s) cannot be retried, because they need your attention first.</comment>',
                    count($failed) - count($retryable),
                ));
            }

            if ($retryable === [] || !$prompter->confirm(sprintf('Retry %d failed project(s)?', count($retryable)), false)) {
                return $results;
            }

            $output->writeln('');

            foreach ($update($retryable) as $result) {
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

    private function resolveAutoBranch(InputInterface $input, Config $config): ?string
    {
        if (!$input->getOption('auto-branch') && !$config->autoBranch) {
            return null;
        }

        $prefix = $input->getOption('branch-prefix') ?? $config->branchPrefix;

        return sprintf('%s-%s', rtrim((string) $prefix, '-'), date('Y-m-d'));
    }
}
