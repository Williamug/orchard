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
use Orchard\Ui\Banner;
use Orchard\Ui\Logo;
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
    private const PORTS_TO_TRY = 10;

    // An update may still be writing files when the first change is seen
    private const SECONDS_BEFORE_RESTART = 3;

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
        $this->addOption('port', null, InputOption::VALUE_REQUIRED, sprintf('Port to listen on <comment>[default: %d, or the next free one]</comment>', self::DEFAULT_PORT));
    }

    protected function handle(InputInterface $input, OutputInterface $output, Config $config, bool $json): int
    {
        $port = $input->getOption('port') === null ? null : filter_var($input->getOption('port'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 65535]]);

        if ($port === false) {
            throw OrchardException::invalidConfig('--port must be a number from 0 to 65535');
        }

        $paths     = array_map(static fn (string $path) => realpath($path) ?: $path, $this->resolvePaths($input, $config));
        $dashboard = new WebDashboard(
            fn () => $this->findProjects($input, $config),
            new BackgroundChecks(
                $this->outdatedRunner,
                $this->auditRunner,
                BackgroundChecks::DEFAULT_PARALLEL,
                $config->timeout,
                $this->npmRunner->isAvailable() ? $this->npmRunner : null,
            ),
            implode("\n", $paths),
            $this->isRecursive($input, $config),
        );
        $server = $port !== null ? new HttpServer($port) : $this->listenOnFreePort();

        if ($port === null && $server->port !== self::DEFAULT_PORT) {
            $output->writeln(sprintf(
                $this->isOrchard(self::DEFAULT_PORT)
                    ? '<comment>Another Orchard dashboard is already open at http://127.0.0.1:%d, so this one uses port %d.</comment>'
                    : '<comment>Port %d is in use, so Orchard uses port %d.</comment>',
                self::DEFAULT_PORT,
                $server->port,
            ));
        }

        $count  = $dashboard->refresh();

        // The menu bar app starts it without interaction
        if ($input->isInteractive()) {
            Banner::show($output, (string) $this->getApplication()?->getVersion());
        }

        $output->writeln(sprintf('<info>' . Logo::NAME . ' – open http://127.0.0.1:%d in your browser</info>', $server->port));
        $output->writeln(sprintf(
            $count > 0 ? 'Found %d Laravel project(s) in %s' : '<comment>Found %d Laravel projects in %s. Go to the folder with your projects and run "orchard park".</comment>',
            $count,
            OutputFormatter::escape(implode(', ', $paths)),
        ));
        $output->writeln('Only this computer can reach it. Press Ctrl+C to stop.');

        // Exiting normally also stops the Composer processes
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);

            foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
                pcntl_signal($signal, static fn () => exit(128 + $signal));
            }
        }

        $installed = $this->installedVersion();
        $changedAt = null;

        while (true) {
            $remaining = $dashboard->update();

            // Nothing happens between requests once all checks are done
            $server->poll($dashboard->handle(...), $remaining > 0 ? 0.1 : 1.0);

            $now       = $this->installedVersion();
            $changedAt = $now === null || $now === $installed ? null : $changedAt ?? microtime(true);

            if ($remaining === 0 && $changedAt !== null && microtime(true) - $changedAt > self::SECONDS_BEFORE_RESTART) {
                $server->stop();

                return $this->restart($server->port, $output);
            }
        }
    }

    /**
     * @throws OrchardException if none of the ports is available
     */
    private function listenOnFreePort(): HttpServer
    {
        for ($port = self::DEFAULT_PORT; $port < self::DEFAULT_PORT + self::PORTS_TO_TRY; $port++) {
            try {
                return new HttpServer($port);
            } catch (OrchardException) {
                // In use: try the next one
            }
        }

        return new HttpServer(0);
    }

    private function isOrchard(int $port): bool
    {
        $page = @file_get_contents(
            sprintf('http://127.0.0.1:%d/', $port),
            context: stream_context_create(['http' => ['timeout' => 1]]),
            length: 4096,
        );

        return is_string($page) && str_contains($page, '<title>Orchard</title>');
    }

    /**
     * Changes when Orchard is updated while this runs. Null while it is being replaced.
     */
    private function installedVersion(): ?string
    {
        $file = \Phar::running(false) ?: dirname(__DIR__) . '/Application.php';
        clearstatcache();
        $stat = @stat($file);

        return $stat === false ? null : implode('-', [$stat['ino'], $stat['size'], $stat['mtime']]);
    }

    /**
     * Continue as the version that is installed now. This one would keep showing its old page, and
     * can't load more of its own code. So nothing new may be used here.
     */
    private function restart(int $port, OutputInterface $output): int
    {
        if (function_exists('pcntl_exec')) {
            @pcntl_exec(PHP_BINARY, [...$_SERVER['argv'], '--port=' . $port]);
        }

        $output->writeln('Orchard was updated. Start it again to use the new version.');

        return self::SUCCESS;
    }
}
