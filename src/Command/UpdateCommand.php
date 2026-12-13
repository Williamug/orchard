<?php

declare(strict_types=1);

namespace Orchard\Command;

use Orchard\DTO\Config;
use Orchard\Exception\OrchardException;
use Orchard\Service\ConfigLoader;
use Orchard\Service\ProjectScanner;
use Orchard\Service\Reporter;
use Orchard\Service\UpdateOrchestrator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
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
        $dryRun     = (bool) $input->getOption('dry-run');
        $parallel   = $this->resolveParallel($input, $config);
        $autoBranch = $this->resolveAutoBranch($input, $config);
        $projects   = $this->findProjects($input, $config);

        if ($projects === [] && !$json) {
            $output->writeln('<comment>No Laravel projects found.</comment>');
            return Command::SUCCESS;
        }

        if ($input->getOption('interactive') && !$json) {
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
        }

        $start   = microtime(true);
        $results = $this->orchestrator->run(
            $projects,
            dryRun: $dryRun,
            parallel: $parallel,
            autoBranchName: $autoBranch,
            timeout: $config->timeout,
        );
        $elapsed = microtime(true) - $start;

        if ($json) {
            $this->reporter->renderUpdateJson($output, $results, $elapsed);
        } else {
            $this->reporter->renderUpdateHuman($output, $results, $elapsed);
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
     * @param list<\Orchard\DTO\Project> $projects
     * @return list<\Orchard\DTO\Project>
     */
    private function promptForProjects(InputInterface $input, OutputInterface $output, array $projects): array
    {
        $choices = [];
        foreach ($projects as $index => $project) {
            $choices[$project->name] = $project->name . ' <comment>(' . $project->path . ')</comment>';
        }

        $question = new ChoiceQuestion(
            'Select projects to update (comma separated names, or indices):',
            array_values($choices)
        );
        $question->setMultiselect(true);

        $helper   = $this->getHelper('question');
        $selected = $helper->ask($input, $output, $question);

        // Map back to Project DTOs
        $selectedNames = [];
        foreach ($selected as $choice) {
            // Choice is the value from the array, e.g. "my-project <comment>(/path)</comment>"
            // ChoiceQuestion returns the string if we pass indexed array, or key if we pass associative.
            // Let's use name directly by using names as choices.
            $selectedNames[] = explode(' ', $choice)[0];
        }

        return array_values(array_filter($projects, fn($p) => in_array($p->name, $selectedNames, true)));
    }
}
