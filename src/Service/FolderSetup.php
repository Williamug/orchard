<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\Config;
use Orchard\Exception\OrchardException;
use Orchard\Ui\Banner;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * Finds out where the projects are the first time Orchard needs to know.
 */
class FolderSetup
{
    private readonly FolderDetector $detector;

    public function __construct(
        private readonly ConfigLoader $configLoader,
        private readonly ProjectScanner $scanner,
    ) {
        $this->detector = new FolderDetector($configLoader->homeDirectory);
    }

    /**
     * Offer the folders that other tools use, and save them.
     *
     * Without someone to ask, they are used for this run only, and only by commands
     * that change nothing: Orchard must not update projects that nobody told it about.
     */
    public function prepare(InputInterface $input, OutputInterface $output, Config $config, bool $changesProjects = false, bool $json = false): Config
    {
        $found = $config->basePaths === [] ? $this->detect($config) : [];

        if ($found === []) {
            return $config;
        }

        $paths = array_map(strval(...), array_keys($found));

        if ($json || !$this->canAsk($input)) {
            return $changesProjects ? $config : $config->withBasePaths($paths);
        }

        Banner::show($output);
        $output->writeln('<info>Orchard found your projects:</info>');

        foreach ($found as $path => [$tool, $count]) {
            $output->writeln(sprintf(
                '  %s  <fg=gray>%d project(s)%s</>',
                OutputFormatter::escape($this->configLoader->shorten((string) $path)),
                $count,
                $tool !== null ? ', used by ' . $tool : '',
            ));
        }

        $question = count($paths) === 1 ? 'Use this folder from now on?' : 'Use these folders from now on?';

        if (!(new QuestionHelper())->ask($input, $output, new ConfirmationQuestion(sprintf('%s [<comment>Y/n</comment>] ', $question)))) {
            $output->writeln(['Then go to the folder with your projects and run <info>orchard park</info>.', '']);

            return $config;
        }

        $this->configLoader->saveBasePaths($paths);
        $output->writeln(['<info>✔ Saved.</info> Add others with <info>orchard park</info>, and see them with <info>orchard parked</info>.', '']);

        return $config->withBasePaths($paths);
    }

    /**
     * @return array<string, array{string|null, int}> The tool and the number of projects, by folder
     */
    public function detect(Config $config): array
    {
        $found = [];

        foreach ($this->detector->detect() as $path => $tool) {
            $count = $this->count((string) $path, $config);

            if ($count > 0) {
                $found[$path] = [$tool, $count];
            }
        }

        return $found;
    }

    public function count(string $path, Config $config): int
    {
        try {
            return count($this->scanner->find($path, $config->recursive, $config->exclude));
        } catch (OrchardException) {
            // Not readable: the commands say so when it is used
            return 0;
        }
    }

    private function canAsk(InputInterface $input): bool
    {
        return $input->isInteractive()
            && (($input instanceof StreamableInputInterface && $input->getStream() !== null)
                || (defined('STDIN') && stream_isatty(STDIN)));
    }
}
