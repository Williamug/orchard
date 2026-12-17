<?php

declare(strict_types=1);

namespace Orchard\Command;

use Orchard\Exception\OrchardException;
use Orchard\Service\ConfigLoader;
use Orchard\Service\FolderSetup;
use Orchard\Service\Notifier;
use Orchard\Service\Scheduler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'schedule',
    description: 'Run "orchard check" every day, and get a desktop notification when a project has a new problem.',
)]
class ScheduleCommand extends Command
{
    /**
     * @param string|null $binary The Orchard executable the job runs; found when null
     */
    public function __construct(
        private readonly ConfigLoader $configLoader,
        private readonly FolderSetup $setup,
        private readonly Scheduler $scheduler,
        private readonly Notifier $notifier,
        private readonly ?string $binary = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('time', 't', InputOption::VALUE_REQUIRED, 'Time of day to check, such as 09:00', '09:00')
            ->addOption('remove', null, InputOption::VALUE_NONE, 'Stop the daily check')
            ->addOption('path', 'p', InputOption::VALUE_REQUIRED, 'Base path to check (default: your parked folders)')
            ->addOption('recursive', 'r', InputOption::VALUE_NONE, 'Check recursively')
            ->addOption('exclude', null, InputOption::VALUE_REQUIRED, 'Comma-separated list of project names to exclude')
            ->addOption('no-npm', null, InputOption::VALUE_NONE, 'Only check Composer packages');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            return $input->getOption('remove') ? $this->remove($output) : $this->install($input, $output);
        } catch (OrchardException $e) {
            $output->writeln(sprintf('<error>%s</error>', $e->getMessage()));

            return Command::INVALID;
        }
    }

    private function remove(OutputInterface $output): int
    {
        $output->writeln($this->scheduler->remove()
            ? '<info>The daily check is stopped.</info>'
            : 'There was no daily check to stop.');

        return Command::SUCCESS;
    }

    private function install(InputInterface $input, OutputInterface $output): int
    {
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', (string) $input->getOption('time'), $time) !== 1) {
            $output->writeln('<error>--time must be a time of day such as 09:00 or 18:30.</error>');

            return Command::INVALID;
        }

        $command = [PHP_BINARY, $this->binary ?? $this->findBinary(), 'check', '--no-ansi'];
        $path    = $input->getOption('path');

        if ($path !== null) {
            $real = realpath($path);

            if ($real === false || !is_dir($real)) {
                throw OrchardException::invalidPath($path);
            }

            // The job does not start in this directory
            $command[] = '--path=' . $real;
        } elseif ($this->setup->prepare($input, $output, $this->configLoader->load(), changesProjects: true)->basePaths === []) {
            $output->writeln('<error>Tell Orchard where your projects are first: go to their folder and run "orchard park", or add --path.</error>');

            return Command::INVALID;
        }

        foreach (['recursive', 'no-npm'] as $flag) {
            if ($input->getOption($flag)) {
                $command[] = '--' . $flag;
            }
        }

        if ((string) $input->getOption('exclude') !== '') {
            $command[] = '--exclude=' . $input->getOption('exclude');
        }

        $replaced = $this->scheduler->installed() !== null;
        $where    = $this->scheduler->install($command, (int) $time[1], (int) $time[2]);

        $output->writeln(sprintf(
            '<info>%s Orchard will check your projects every day at %02d:%02d.</info>',
            $replaced ? 'Updated.' : 'Done.',
            (int) $time[1],
            (int) $time[2],
        ));
        $output->writeln('A desktop notification tells you about new vulnerabilities, and about Laravel or PHP versions losing their security fixes.');

        if ($this->scheduler->catchesUp()) {
            $output->writeln('If your Mac is asleep at that time, the check runs when it wakes.');
        }

        $output->writeln(sprintf('  Job   %s', $where));
        $output->writeln(sprintf('  Log   %s', $this->scheduler->logFile()));
        $output->writeln('');
        $output->writeln('Run "orchard check" to check now, and "orchard schedule --remove" to stop.');

        if (!$this->notifier->isAvailable()) {
            $output->writeln('<comment>No way to show notifications was found. On Linux, install notify-send (libnotify). Results are still written to the log.</comment>');
        }

        return Command::SUCCESS;
    }

    private function findBinary(): string
    {
        $phar = \Phar::running(false);

        if ($phar !== '') {
            return $phar;
        }

        $script = realpath((string) ($_SERVER['argv'][0] ?? ''));

        return $script !== false ? $script : throw OrchardException::scheduleFailed('could not find the Orchard executable');
    }
}
