<?php

declare(strict_types=1);

namespace Orchard\Command;

use Orchard\DTO\Config;
use Orchard\DTO\Project;
use Orchard\Exception\OrchardException;
use Orchard\Service\ConfigLoader;
use Orchard\Service\ProjectScanner;
use Orchard\Service\ProjectSelector;
use Orchard\Service\Reporter;
use Orchard\Service\UpdateOrchestrator;
use Orchard\Service\UpdateProgress;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;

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
        private readonly ProjectSelector $selector,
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

        if ($interactive) {
            $projects = $this->promptForProjects($input, $output, $projects);
            if ($projects === []) {
                $output->writeln('<comment>No projects selected. Aborting.</comment>');
                return Command::SUCCESS;
            }
        }

        if (!$json) {
            $parallelInfo = $parallel > 1
                ? sprintf(' <comment>[parallel: %d (max: %d)]</comment>', $parallel, $this->orchestrator->getMaxParallel())
                : '';

            $output->writeln(sprintf(
                '<info>🍃 Orchard – updating %d project(s)%s%s</info>',
                count($projects),
                $dryRun ? ' <comment>[dry-run]</comment>' : '',
                $parallelInfo,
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
        $elapsed  = microtime(true) - $start;
        $progress?->clear();

        if ($json) {
            $this->reporter->renderUpdateJson($output, $results, $elapsed);
        } else {
            $this->reporter->renderUpdateSummary($output, $results, $elapsed);
        }

        return $this->orchestrator->hasFailed($results) ? Command::FAILURE : Command::SUCCESS;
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

    /**
     * @param non-empty-list<Project> $projects
     * @return list<Project>
     */
    private function promptForProjects(InputInterface $input, OutputInterface $output, array $projects): array
    {
        $question = new ChoiceQuestion(
            'Select projects to update (names or numbers, separated by commas):',
            array_map(
                static fn (Project $p) => OutputFormatter::escape($p->name)
                    . ' <comment>(' . OutputFormatter::escape($p->path) . ')</comment>',
                $projects,
            ),
        );
        $question->setMultiselect(true);
        $question->setAutocompleterValues(array_unique(array_column($projects, 'name')));
        $question->setValidator(fn (?string $answer) => $this->selector->select($projects, (string) $answer));

        return $this->getHelper('question')->ask($input, $output, $question);
    }
}
