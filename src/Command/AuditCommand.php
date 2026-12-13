<?php

declare(strict_types=1);

namespace Orchard\Command;

use Orchard\DTO\AuditResult;
use Orchard\DTO\Config;
use Orchard\Service\AuditRunner;
use Orchard\Service\ConfigLoader;
use Orchard\Service\ProjectScanner;
use Orchard\Service\Reporter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'audit',
    description: 'Check the locked dependencies of all detected Laravel projects for known vulnerabilities.',
)]
class AuditCommand extends ProjectCommand
{
    public function __construct(
        ConfigLoader $configLoader,
        ProjectScanner $scanner,
        Reporter $reporter,
        private readonly AuditRunner $runner,
    ) {
        parent::__construct($configLoader, $scanner, $reporter);
    }

    protected function handle(InputInterface $input, OutputInterface $output, Config $config, bool $json): int
    {
        $projects = $this->findProjects($input, $config);

        if ($projects === [] && !$json) {
            $output->writeln('<comment>No Laravel projects found.</comment>');
            return Command::SUCCESS;
        }

        if (!$json) {
            $output->writeln(sprintf('<info>🍃 Orchard – auditing %d project(s)</info>', count($projects)));
            $output->writeln('');
        }

        $results = [];

        foreach ($projects as $project) {
            $results[] = $result = $this->runner->check($project, $config->timeout);

            if (!$json) {
                $this->reporter->renderAuditResult($output, $result);
            }
        }

        if ($json) {
            $this->reporter->renderAuditJson($output, $results);
        } else {
            $this->reporter->renderAuditSummary($output, $results);
        }

        // A project that could not be checked is not known to be safe
        $passed = array_filter($results, static fn (AuditResult $r) => $r->passed());

        return count($passed) === count($results) ? Command::SUCCESS : Command::FAILURE;
    }
}
