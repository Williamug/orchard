<?php

declare(strict_types=1);

namespace Orchard\Command;

use Orchard\Exception\OrchardException;
use Orchard\Service\ConfigLoader;
use Orchard\Service\FolderSetup;
use Orchard\Service\ProjectScanner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'park',
    description: 'Tell Orchard that your projects are in this folder, or in the folders you name.',
)]
class ParkCommand extends Command
{
    private readonly FolderSetup $setup;

    public function __construct(
        private readonly ConfigLoader $configLoader,
        ProjectScanner $scanner,
    ) {
        $this->setup = new FolderSetup($configLoader, $scanner);

        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('folders', InputArgument::IS_ARRAY, 'Folders with projects (default: the current one)')
            ->addOption('recursive', 'r', InputOption::VALUE_NONE, 'From now on, look in all subfolders of every parked folder, not only the first level');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $config  = $this->configLoader->load();
            $parked  = $config->basePaths;
            $folders = [];

            foreach ($input->getArgument('folders') ?: [getcwd() ?: '.'] as $folder) {
                $folders[] = is_dir($folder) && realpath($folder) !== false ? realpath($folder) : throw OrchardException::invalidPath($folder);
            }

            $recursive = (bool) $input->getOption('recursive');
            $known     = array_map(static fn (string $path) => realpath($path) ?: $path, $parked);
            $new       = array_values(array_diff(array_unique($folders), $known));
            $this->configLoader->saveBasePaths([...$parked, ...$new], $recursive ? true : null);
            $config = $this->configLoader->load();
        } catch (OrchardException $e) {
            $output->writeln(sprintf('<error>%s</error>', OutputFormatter::escape($e->getMessage())));

            return Command::INVALID;
        }

        foreach (array_unique($folders) as $folder) {
            $count = $this->setup->count($folder, $config);

            $output->writeln(sprintf(
                '<info>✔ %s</info> %s – %d project(s)',
                OutputFormatter::escape($this->configLoader->shorten($folder)),
                in_array($folder, $new, true) ? 'is parked' : 'was already parked',
                $count,
            ));

            if ($count === 0) {
                $output->writeln($config->recursive
                    ? '<comment>  There are no Laravel projects in it yet. Orchard will find them when there are.</comment>'
                    : '<comment>  Orchard looks in it and one level deeper. If your projects are deeper inside, run "orchard park --recursive".</comment>');
            }
        }

        $output->writeln('');
        $output->writeln('See them with <info>orchard serve</info>, from any folder.');

        return Command::SUCCESS;
    }
}
