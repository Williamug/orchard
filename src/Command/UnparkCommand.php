<?php

declare(strict_types=1);

namespace Orchard\Command;

use Orchard\Exception\OrchardException;
use Orchard\Service\ConfigLoader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'unpark',
    description: 'Stop looking for projects in this folder, or in the folders you name. Deletes nothing.',
)]
class UnparkCommand extends Command
{
    public function __construct(
        private readonly ConfigLoader $configLoader,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('folders', InputArgument::IS_ARRAY, 'Folders to remove (default: the current one)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $parked  = $this->configLoader->load()->basePaths;
            $left    = $parked;
            $unknown = [];

            foreach ($input->getArgument('folders') ?: [getcwd() ?: '.'] as $folder) {
                // The folder may be gone, which is a reason to remove it
                $names  = [$this->configLoader->expandHome(rtrim($folder, '/\\')), realpath($folder)];
                $before = count($left);
                $left   = array_values(array_filter(
                    $left,
                    static fn (string $path) => !in_array(rtrim($path, '/\\'), $names, true) && (realpath($path) === false || realpath($path) !== $names[1]),
                ));

                if (count($left) === $before) {
                    $unknown[] = $folder;
                }
            }

            if ($left !== $parked) {
                $this->configLoader->saveBasePaths($left);
            }
        } catch (OrchardException $e) {
            $output->writeln(sprintf('<error>%s</error>', OutputFormatter::escape($e->getMessage())));

            return Command::INVALID;
        }

        foreach (array_diff($parked, $left) as $path) {
            $output->writeln(sprintf('<info>✔ %s</info> is no longer parked. Nothing in it was changed.', OutputFormatter::escape($this->configLoader->shorten($path))));
        }

        foreach ($unknown as $folder) {
            $output->writeln(sprintf('<comment>%s is not parked. Run "orchard parked" to see which folders are.</comment>', OutputFormatter::escape($folder)));
        }

        return $unknown === [] ? Command::SUCCESS : Command::FAILURE;
    }
}
