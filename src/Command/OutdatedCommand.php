<?php

declare(strict_types=1);

namespace Orchard\Command;

use Orchard\DTO\Config;
use Orchard\DTO\Project;
use Orchard\Service\ConfigLoader;
use Orchard\Service\OutdatedRunner;
use Orchard\Service\ProjectScanner;
use Orchard\Service\Reporter;
use Orchard\Ui\Logo;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'outdated',
    description: 'Check for outdated dependencies across all detected Laravel projects.',
)]
class OutdatedCommand extends ProjectCommand
{
    public function __construct(
        ConfigLoader $configLoader,
        ProjectScanner $scanner,
        Reporter $reporter,
        private readonly OutdatedRunner $runner,
    ) {
        parent::__construct($configLoader, $scanner, $reporter);
    }

    protected function handle(InputInterface $input, OutputInterface $output, Config $config, bool $json): int
    {
        $projects = $this->findProjects($input, $config);

        if (!$json && $projects !== []) {
            $output->writeln(sprintf('<info>' . Logo::NAME . ' – checking outdated packages for %d project(s)</info>', count($projects)));
        }

        // Sequential for now, as this is a read-only check
        $results = array_map(
            fn (Project $project) => $this->runner->check($project, $config->timeout),
            $projects,
        );

        if ($json) {
            $this->reporter->renderOutdatedJson($output, $results);
        } else {
            $this->reporter->renderOutdatedHuman($output, $results);
        }

        return Command::SUCCESS;
    }
}
