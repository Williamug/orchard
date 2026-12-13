<?php

declare(strict_types=1);

namespace Orchard\Command;

use Orchard\DTO\Config;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'scan',
    description: 'Scan a directory for Laravel projects.',
)]
class ScanCommand extends ProjectCommand
{
    protected function handle(InputInterface $input, OutputInterface $output, Config $config, bool $json): int
    {
        $projects = $this->findProjects($input, $config);

        if ($json) {
            $this->reporter->renderScanJson($output, $projects);
        } else {
            $this->reporter->renderScanHuman($output, $projects);
        }

        return Command::SUCCESS;
    }
}
