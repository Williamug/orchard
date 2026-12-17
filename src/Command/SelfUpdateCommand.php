<?php

declare(strict_types=1);

namespace Orchard\Command;

use Orchard\Exception\OrchardException;
use Orchard\Service\SelfUpdater;
use Orchard\Ui\Banner;
use Orchard\Ui\Logo;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'self-update',
    description: 'Update the Orchard binary to the latest version.',
)]
class SelfUpdateCommand extends Command
{
    public function __construct(
        private readonly SelfUpdater $updater,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (\Phar::running() === '') {
            $io->warning('Orchard is not running as a PHAR, so it cannot update itself.');
            $io->note(str_contains(__DIR__, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR)
                ? 'Installed with Composer: run "composer global update williamug/orchard".'
                : 'Installed from source: run "git pull" and "composer install".');
            return Command::INVALID;
        }

        $io->title(Logo::NAME . ' Self-Update');

        $currentVersion = $this->getApplication()->getVersion();
        $io->text("Current version: <comment>{$currentVersion}</comment>");
        $io->text('Checking for latest version...');

        try {
            $release = $this->updater->latestRelease();
            $io->text("Latest version:  <info>{$release->version}</info>");

            if (version_compare($currentVersion, $release->version, '>=')) {
                $io->success('You are already using the latest version.');
                return Command::SUCCESS;
            }

            if (!$io->confirm("Update to {$release->version}?", true)) {
                $io->text('Update cancelled.');
                return Command::SUCCESS;
            }

            $io->text('Downloading and verifying update...');
            $phar       = realpath(\Phar::running(false)) ?: \Phar::running(false);
            $canWelcome = $input->isInteractive() && Banner::fits($output);

            // Resolve symlinks, so the PHAR is replaced and not the link to it
            $this->updater->install($release, $phar);
        } catch (OrchardException $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        // The PHAR on disk is now a different file, so no class can be loaded from it
        // any more. Only use what has already run: text() is safe, success() is not.
        $io->text("<info>Successfully updated to {$release->version}!</info>");

        // The new version introduces itself. It is a separate process, so it loads its own classes.
        if ($canWelcome) {
            passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($phar));
        }

        return Command::SUCCESS;
    }
}
