<?php

declare(strict_types=1);

namespace Orchard\Command;

use Orchard\DTO\AuditResult;
use Orchard\DTO\Config;
use Orchard\DTO\NpmAuditResult;
use Orchard\Service\AuditRunner;
use Orchard\Service\ConfigLoader;
use Orchard\Service\NpmAuditRunner;
use Orchard\Service\ProjectScanner;
use Orchard\Service\Reporter;
use Orchard\Ui\Logo;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'audit',
    description: 'Check the locked Composer and npm packages of all detected Laravel projects for known vulnerabilities.',
)]
class AuditCommand extends ProjectCommand
{
    public function __construct(
        ConfigLoader $configLoader,
        ProjectScanner $scanner,
        Reporter $reporter,
        private readonly AuditRunner $runner,
        private readonly NpmAuditRunner $npmRunner,
    ) {
        parent::__construct($configLoader, $scanner, $reporter);
    }

    protected function configure(): void
    {
        parent::configure();

        $this->addOption('no-npm', null, InputOption::VALUE_NONE, 'Only check Composer packages, not JavaScript packages');
    }

    protected function handle(InputInterface $input, OutputInterface $output, Config $config, bool $json): int
    {
        $projects = $this->findProjects($input, $config);

        if ($projects === [] && !$json) {
            $output->writeln('<comment>No Laravel projects found.</comment>');
            return Command::SUCCESS;
        }

        $useNpm = !$input->getOption('no-npm') && $this->npmRunner->isAvailable();

        if (!$json) {
            $output->writeln(sprintf('<info>' . Logo::NAME . ' – auditing %d project(s)</info>', count($projects)));

            if (!$useNpm && !$input->getOption('no-npm')) {
                $output->writeln('<comment>npm is not installed, so JavaScript packages are not checked.</comment>');
            }

            $output->writeln('');
        }

        $results = [];
        $npm     = [];

        foreach ($projects as $index => $project) {
            $results[$index] = $result = $this->runner->check($project, $config->timeout);

            if ($useNpm && $this->npmRunner->applies($project)) {
                $npm[$index] = $this->npmRunner->check($project, $config->timeout);
            }

            if (!$json) {
                $this->reporter->renderAuditResult($output, $result, $npm[$index] ?? null);
            }
        }

        if ($json) {
            $this->reporter->renderAuditJson($output, $results, $useNpm ? $npm : null);
        } else {
            $this->reporter->renderAuditSummary($output, $results, $npm);
        }

        // A project that could not be checked is not known to be safe
        $failed = array_filter($results, static fn (AuditResult $r) => !$r->passed())
            + array_filter($npm, static fn (NpmAuditResult $r) => !$r->passed());

        return $failed === [] ? Command::SUCCESS : Command::FAILURE;
    }
}
