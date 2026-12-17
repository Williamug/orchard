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
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'parked',
    description: 'Show the folders where Orchard looks for projects.',
)]
class ParkedCommand extends Command
{
    private readonly FolderSetup $setup;

    public function __construct(
        private readonly ConfigLoader $configLoader,
        ProjectScanner $scanner,
    ) {
        $this->setup = new FolderSetup($configLoader, $scanner);

        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $config = $this->configLoader->load();
        } catch (OrchardException $e) {
            $output->writeln(sprintf('<error>%s</error>', OutputFormatter::escape($e->getMessage())));

            return Command::INVALID;
        }

        foreach ($config->basePaths as $path) {
            $output->writeln(sprintf(
                '<info>%s</info>  %s',
                OutputFormatter::escape($this->configLoader->shorten($path)),
                is_dir($path) ? sprintf('%d project(s)', $this->setup->count($path, $config)) : '<comment>does not exist: remove it with "orchard unpark"</comment>',
            ));
        }

        if ($config->basePaths === []) {
            $output->writeln('No folder is parked. Go to the folder with your projects and run <info>orchard park</info>.');
        } elseif ($config->recursive) {
            $output->writeln('<fg=gray>Orchard looks in all their subfolders.</>');
        }

        $parked = array_map(static fn (string $path) => realpath($path) ?: $path, $config->basePaths);
        $others = array_filter(
            $this->setup->detect($config),
            static fn (array $found, string $path) => $found[0] !== null && array_filter(
                $parked,
                // With "recursive", the folders inside a parked one are included
                static fn (string $start) => (realpath($path) ?: $path) === $start
                    || ($config->recursive && str_starts_with(realpath($path) ?: $path, $start . DIRECTORY_SEPARATOR)),
            ) === [],
            ARRAY_FILTER_USE_BOTH,
        );

        if ($others !== []) {
            $output->writeln(['', 'Not parked, but used by other tools:']);
        }

        foreach ($others as $path => [$tool, $count]) {
            $output->writeln(sprintf('  %s  <fg=gray>%d project(s), used by %s</>', OutputFormatter::escape($this->configLoader->shorten($path)), $count, $tool));
        }

        return Command::SUCCESS;
    }
}
