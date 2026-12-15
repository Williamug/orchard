<?php

declare(strict_types=1);

namespace Orchard\Command;

use Orchard\DTO\Config;
use Orchard\Exception\OrchardException;
use Orchard\Service\AuditRunner;
use Orchard\Service\ConfigLoader;
use Orchard\Service\NpmAuditRunner;
use Orchard\Service\OutdatedRunner;
use Orchard\Service\ProjectScanner;
use Orchard\Service\Reporter;
use Orchard\Ui\BackgroundChecks;
use Orchard\Web\HttpServer;
use Orchard\Web\WebDashboard;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'serve',
    description: 'Show all detected Laravel projects on a read-only page in your browser.',
)]
class ServeCommand extends ProjectCommand
{
    private const DEFAULT_PORT = 8484;

    public function __construct(
        ConfigLoader $configLoader,
        ProjectScanner $scanner,
        Reporter $reporter,
        private readonly OutdatedRunner $outdatedRunner,
        private readonly AuditRunner $auditRunner,
        private readonly NpmAuditRunner $npmRunner,
    ) {
        parent::__construct($configLoader, $scanner, $reporter);
    }

    protected function configure(): void
    {
        $this->addProjectOptions();
        $this->addOption('port', null, InputOption::VALUE_REQUIRED, 'Port to listen on', self::DEFAULT_PORT);
    }

    protected function handle(InputInterface $input, OutputInterface $output, Config $config, bool $json): int
    {
        $port = filter_var($input->getOption('port'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 65535]]);

        if ($port === false) {
            throw OrchardException::invalidConfig('--port must be a number from 0 to 65535');
        }

        $path      = $this->resolvePath($input, $config);
        $path      = realpath($path) ?: $path;
        $dashboard = new WebDashboard(
            fn () => $this->findProjects($input, $config),
            new BackgroundChecks(
                $this->outdatedRunner,
                $this->auditRunner,
                BackgroundChecks::DEFAULT_PARALLEL,
                $config->timeout,
                $this->npmRunner->isAvailable() ? $this->npmRunner : null,
            ),
            $path,
            $this->isRecursive($input, $config),
        );
        $server = new HttpServer($port);

        $count  = $dashboard->refresh();

        $output->writeln(sprintf('<info>🍃 Orchard – open http://127.0.0.1:%d in your browser</info>', $server->port));
        $output->writeln(sprintf(
            $count > 0 ? 'Found %d Laravel project(s) in %s' : '<comment>Found %d Laravel projects in %s. Use --path to look somewhere else.</comment>',
            $count,
            OutputFormatter::escape($path),
        ));
        $output->writeln('Only this computer can reach it. Press Ctrl+C to stop.');

        // Exiting normally also stops the Composer processes
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);

            foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
                pcntl_signal($signal, static fn () => exit(128 + $signal));
            }
        }

        while (true) {
            // Nothing happens between requests once all checks are done
            $server->poll($dashboard->handle(...), $dashboard->update() > 0 ? 0.1 : 1.0);
        }
    }
}
