<?php

declare(strict_types=1);

namespace Orchard\Command;

use Orchard\DTO\Config;
use Orchard\Exception\OrchardException;
use Orchard\Service\AuditRunner;
use Orchard\Service\ConfigLoader;
use Orchard\Service\NpmAuditRunner;
use Orchard\Service\NpmUpdater;
use Orchard\Service\OutdatedRunner;
use Orchard\Service\ProjectScanner;
use Orchard\Service\Reporter;
use Orchard\Service\TerminalPrompter;
use Orchard\Service\UpdateOrchestrator;
use Orchard\Ui\BackgroundChecks;
use Orchard\Ui\Dashboard;
use Orchard\Ui\Screen;
use Orchard\Ui\TerminalUi;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'ui',
    description: 'Browse and update all detected Laravel projects on one screen.',
)]
class UiCommand extends ProjectCommand
{
    public function __construct(
        ConfigLoader $configLoader,
        private readonly ProjectScanner $projectScanner,
        Reporter $reporter,
        private readonly UpdateOrchestrator $orchestrator,
        private readonly OutdatedRunner $outdatedRunner,
        private readonly AuditRunner $auditRunner,
        private readonly NpmAuditRunner $npmRunner,
    ) {
        parent::__construct($configLoader, $projectScanner, $reporter);
    }

    protected function configure(): void
    {
        $this->addProjectOptions();
    }

    protected function changesProjects(): bool
    {
        return true;
    }

    protected function handle(InputInterface $input, OutputInterface $output, Config $config, bool $json): int
    {
        if (!$input->isInteractive() || !TerminalPrompter::isSupported($output)) {
            throw OrchardException::uiUnavailable();
        }

        $projects = $this->findProjects($input, $config);

        if ($projects === []) {
            $output->writeln(Reporter::NOTHING_FOUND);
            return Command::SUCCESS;
        }

        (new TerminalUi(
            new Screen($output),
            new Dashboard(
                $projects,
                $config->autoBranch ? $config->updateBranch() : null,
                $config->checks,
                // npm is chosen by default whenever it can run
                (new NpmUpdater())->isAvailable(),
            ),
            new BackgroundChecks(
                $this->outdatedRunner,
                $this->auditRunner,
                BackgroundChecks::DEFAULT_PARALLEL,
                $config->timeout,
                $this->npmRunner->isAvailable() ? $this->npmRunner : null,
            ),
            $this->orchestrator,
            $this->projectScanner,
            $config->parallel,
            $config->timeout,
        ))->run();

        return Command::SUCCESS;
    }
}
