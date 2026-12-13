<?php

declare(strict_types=1);

namespace Orchard\Command;

use Orchard\DTO\Config;
use Orchard\DTO\StatusResult;
use Orchard\Service\ComposerRunner;
use Orchard\Service\ConfigLoader;
use Orchard\Service\ProjectScanner;
use Orchard\Service\Reporter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'status',
    description: 'Display status of all detected Laravel projects.',
)]
class StatusCommand extends ProjectCommand
{
    public function __construct(
        ConfigLoader $configLoader,
        ProjectScanner $scanner,
        Reporter $reporter,
        private readonly ComposerRunner $composerRunner,
    ) {
        parent::__construct($configLoader, $scanner, $reporter);
    }

    protected function handle(InputInterface $input, OutputInterface $output, Config $config, bool $json): int
    {
        $results = array_map(
            fn ($project) => new StatusResult(
                project: $project,
                composerVersion: $this->composerRunner->getVersion($project->path),
            ),
            $this->findProjects($input, $config),
        );

        if ($json) {
            $this->reporter->renderStatusJson($output, $results);
        } else {
            $this->reporter->renderStatusHuman($output, $results);
        }

        return Command::SUCCESS;
    }
}
