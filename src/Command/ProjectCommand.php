<?php

declare(strict_types=1);

namespace Orchard\Command;

use Orchard\DTO\Config;
use Orchard\DTO\Project;
use Orchard\Exception\OrchardException;
use Orchard\Service\ConfigLoader;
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
            return $this->handle($input, $output, $this->configLoader->load(), $json);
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
            $this->resolvePath($input, $config),
            $this->isRecursive($input, $config),
            $this->resolveExclude($input, $config),
        );
    }

    protected function resolvePath(InputInterface $input, Config $config): string
    {
        $cliPath = $input->getOption('path');

        if ($cliPath !== null) {
            return is_dir($cliPath) ? $cliPath : throw OrchardException::invalidPath($cliPath);
        }

        if ($config->basePath === null) {
            return getcwd() ?: '.';
        }

        // Checked here rather than on load, so that --path works regardless
        if (preg_match('~^(/|\\\\\\\\|[A-Za-z]:[/\\\\])~', $config->basePath) !== 1) {
            throw OrchardException::invalidConfig(
                sprintf('"base_path" must be absolute or start with ~/, got "%s"', $config->basePath),
            );
        }

        if (!is_dir($config->basePath)) {
            throw OrchardException::invalidConfig(
                sprintf('"base_path" does not exist or is not a directory: %s', $config->basePath),
            );
        }

        return $config->basePath;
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
