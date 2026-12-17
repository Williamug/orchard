<?php

declare(strict_types=1);

namespace Orchard\Command;

use Orchard\Exception\OrchardException;
use Orchard\Service\MenuBarInstaller;
use Orchard\Service\Scheduler;
use Orchard\Ui\Logo;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'menubar',
    description: 'Install or update the menu bar app, which shows which projects need attention, or remove it.',
)]
class MenuBarCommand extends Command
{
    public function __construct(
        private readonly MenuBarInstaller $installer,
        private readonly ?Scheduler $scheduler = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('action', InputArgument::OPTIONAL, '"install" to install or update it, "remove" to remove it', 'install')
            ->addOption('no-start', null, InputOption::VALUE_NONE, 'Install without starting the app')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Install the latest release even if it is already installed');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = (string) $input->getArgument('action');

        try {
            return match ($action) {
                'install' => $this->install($output, !$input->getOption('no-start'), (bool) $input->getOption('force')),
                'remove'  => $this->remove($output),
                default   => throw OrchardException::invalidConfig(sprintf('Unknown action "%s": use "install" or "remove"', $action)),
            };
        } catch (OrchardException $e) {
            $output->writeln(sprintf('<error>%s</error>', $e->getMessage()));

            return Command::FAILURE;
        }
    }

    private function install(OutputInterface $output, bool $start, bool $force): int
    {
        if (!$this->installer->isSupported()) {
            throw OrchardException::menuBarFailed(sprintf('there is no menu bar app for %s', PHP_OS_FAMILY));
        }

        $output->writeln('<info>' . Logo::NAME . ' – menu bar app</info>');
        $output->writeln('Looking for the latest release…');
        $release   = $this->installer->latest();
        $previous  = $this->installer->installed();
        $installed = $this->installer->installedVersion();

        if (!$force && $installed !== null && version_compare($installed, $release['version'], '>=')) {
            $output->writeln(sprintf('<info>✔ Orchard %s is installed, which is the latest version.</info>', $installed));
            $output->writeln('<fg=gray>To install it again, add --force.</>');

            return Command::SUCCESS;
        }

        $output->writeln(sprintf('Downloading and verifying version %s…', $release['version']));
        $where = $this->installer->install($release, $start);

        $output->writeln(sprintf(
            '<info>✔ %s Orchard %s: %s</info>',
            $previous !== null || $installed !== null ? sprintf('Updated%s to', $installed !== null && $installed !== $release['version'] ? ' from ' . $installed : '') : 'Installed',
            $release['version'],
            $where,
        ));

        if (PHP_OS_FAMILY !== 'Windows') {
            $output->writeln($start
                ? 'It is running: look for the leaf in your menu bar. Its menu can start it at login.'
                : 'Start it from your Applications or your desktop\'s menu.');
        }

        $output->writeln('Run "orchard menubar install" again to update it.');

        // Both would notify about the same problems
        if ($this->scheduler?->installed() !== null) {
            $output->writeln('');
            $output->writeln('<comment>The daily check of "orchard schedule" is also installed, so new problems would be announced twice.</comment>');
            $output->writeln('<comment>The app checks every six hours by itself: run "orchard schedule --remove" to keep only the app.</comment>');
        }

        return Command::SUCCESS;
    }

    private function remove(OutputInterface $output): int
    {
        $removed = $this->installer->remove();

        if ($removed === []) {
            $output->writeln('<comment>The menu bar app is not installed.</comment>');

            return Command::SUCCESS;
        }

        foreach ($removed as $file) {
            $output->writeln(sprintf('<info>✔</info> Removed %s', $file));
        }

        return Command::SUCCESS;
    }
}
