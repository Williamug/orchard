<?php

declare(strict_types=1);

namespace Orchard\Command;

use Orchard\DTO\Config;
use Orchard\DTO\Project;
use Orchard\Exception\OrchardException;
use Orchard\Service\ConfigLoader;
use Orchard\Service\FolderSetup;
use Orchard\Service\ProjectScanner;
use Orchard\Service\Reporter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Base for commands that work on a set of scanned projects.
 *
 * The configuration is loaded when the command runs, not when the application
 * starts, so a broken file never blocks --help, --version or self-update.
 */
abstract class ProjectCommand extends Command
{
    public function __construct(
        private readonly ConfigLoader $configLoader,
        private readonly ProjectScanner $scanner,
        protected readonly Reporter $reporter,
    ) {
        parent::__construct();
    }

    /**
     * @throws OrchardException
     */
    abstract protected function handle(InputInterface $input, OutputInterface $output, Config $config, bool $json): int;

    protected function configure(): void
    {
        $this->addProjectOptions();
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Output as JSON');
    }

    final protected function addProjectOptions(): void
    {
        $this
            ->addOption('path', 'p', InputOption::VALUE_REQUIRED, 'Base path to scan (overrides config and current directory)')
            ->addOption('recursive', 'r', InputOption::VALUE_NONE, 'Scan recursively')
            ->addOption('exclude', null, InputOption::VALUE_REQUIRED, 'Comma-separated list of project names to exclude (overrides config)');
    }

    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = $input->hasOption('json') && $input->getOption('json');

        try {
            $config = $this->prepareFolders($input, $output, $this->configLoader->load(), $json);

            return $this->handle($input, $output, $config, $json);
        } catch (OrchardException $e) {
            if ($json) {
                $this->reporter->renderErrorJson($output, $e->getMessage());
            } else {
                $this->reporter->renderErrorHuman($output, $e->getMessage());
            }

            return Command::INVALID;
        }
    }

    /**
     * @return list<Project>
     */
    protected function findProjects(InputInterface $input, Config $config): array
    {
        $this->scanner->useBranchPrefix($config->branchPrefix);

        return $this->scanner->scan(
            $this->resolvePaths($input, $config),
            $this->isRecursive($input, $config),
            $this->resolveExclude($input, $config),
        );
    }

    /**
     * @return non-empty-list<string>
     */
    protected function resolvePaths(InputInterface $input, Config $config): array
    {
        $cliPath = $input->getOption('path');

        if ($cliPath !== null) {
            return is_dir($cliPath) ? [$cliPath] : throw OrchardException::invalidPath($cliPath);
        }

        // Checked here rather than on load, so that --path works regardless
        foreach ($config->basePaths as $path) {
            if (preg_match('~^(/|\\\\\\\\|[A-Za-z]:[/\\\\])~', $path) !== 1) {
                throw OrchardException::invalidConfig(sprintf('"base_path" must be absolute or start with ~/, got "%s"', $path));
            }

            if (!is_dir($path)) {
                throw OrchardException::invalidConfig(sprintf(
                    '"base_path" does not exist or is not a directory: %s. If it is gone for good, run: orchard unpark "%1$s"',
                    $path,
                ));
            }
        }

        return $config->basePaths ?: [getcwd() ?: '.'];
    }

    /**
     * The first time, find out where the projects are, unless the current folder has some.
     */
    private function prepareFolders(InputInterface $input, OutputInterface $output, Config $config, bool $json): Config
    {
        if ($input->getOption('path') !== null || $config->basePaths !== []
            || $this->scanner->find(getcwd() ?: '.', $this->isRecursive($input, $config)) !== []) {
            return $config;
        }

        return (new FolderSetup($this->configLoader, $this->scanner))->prepare($input, $output, $config, $this->changesProjects(), $json);
    }

    /**
     * Commands that change projects only use folders that were confirmed.
     */
    protected function changesProjects(): bool
    {
        return false;
    }

    protected function isRecursive(InputInterface $input, Config $config): bool
    {
        return $input->getOption('recursive') || $config->recursive;
    }

    /**
     * @return list<string>
     */
    private function resolveExclude(InputInterface $input, Config $config): array
    {
        $cliValue = (string) $input->getOption('exclude');

        if ($cliValue === '') {
            return $config->exclude;
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $cliValue)),
            static fn (string $name) => $name !== '',
        ));
    }
}
