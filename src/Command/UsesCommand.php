<?php

declare(strict_types=1);

namespace Orchard\Command;

use Orchard\DTO\Config;
use Orchard\DTO\PackageUsage;
use Orchard\Service\ConfigLoader;
use Orchard\Service\PackageFinder;
use Orchard\Service\ProjectScanner;
use Orchard\Service\Reporter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Helper\TableStyle;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'uses',
    description: 'Show which projects use a Composer or npm package, at which version, and how far behind the latest they are.',
)]
class UsesCommand extends ProjectCommand
{
    public function __construct(
        ConfigLoader $configLoader,
        ProjectScanner $scanner,
        Reporter $reporter,
        private readonly PackageFinder $finder,
    ) {
        parent::__construct($configLoader, $scanner, $reporter);
    }

    protected function configure(): void
    {
        parent::configure();

        $this->addArgument('package', InputArgument::REQUIRED, 'A Composer package such as livewire/livewire, or an npm package such as vite or @inertiajs/vue3');
    }

    protected function handle(InputInterface $input, OutputInterface $output, Config $config, bool $json): int
    {
        $package = trim((string) $input->getArgument('package'));
        $manager = PackageFinder::manager($package);
        $usages  = [];

        foreach ($this->findProjects($input, $config) as $project) {
            $usage = $this->finder->find($project, $package);

            if ($usage !== null) {
                $usages[] = $usage;
            }
        }

        // Oldest first, as those need the most work
        usort($usages, static fn (PackageUsage $a, PackageUsage $b) => version_compare(
            PackageUsage::normalise($a->installed ?? '999999'),
            PackageUsage::normalise($b->installed ?? '999999'),
        ) ?: strcasecmp($a->project->name, $b->project->name));

        $latest = $usages !== [] ? $this->finder->latest($package, $usages[0]->project->path, $config->timeout ?: 60) : null;

        if ($json) {
            $output->writeln(json_encode([
                'package'  => $package,
                'manager'  => $manager,
                'latest'   => $latest,
                'projects' => array_map(static fn (PackageUsage $usage) => $usage->toArray($latest), $usages),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return Command::SUCCESS;
        }

        if ($usages === []) {
            $output->writeln(sprintf('<comment>No project uses %s.</comment>', $package));

            return Command::SUCCESS;
        }

        $output->writeln(sprintf(
            '<info>🍃 Orchard – %s (%s)</info>, latest %s',
            $package,
            $manager,
            $latest ?? '<comment>unknown</comment>',
        ));
        $output->writeln('');

        $table = new Table($output);
        $table->setStyle((new TableStyle())->setHorizontalBorderChars('')->setVerticalBorderChars('')->setDefaultCrossingChar('')->setCellRowContentFormat('%s   ')->setCellHeaderFormat('<fg=gray>%s</>'));
        $table->setHeaders(['Project', 'Requires', 'Installed', '']);

        foreach ($usages as $usage) {
            $table->addRow([
                $usage->project->name,
                $usage->isDirect() ? $usage->constraint . ($usage->dev ? ' <fg=gray>(dev)</>' : '') : '<fg=gray>indirectly</>',
                $usage->installed ?? '<fg=gray>not installed</>',
                match ($usage->standing($latest)) {
                    'latest'  => '<info>latest</info>',
                    'update'  => '<comment>update available</comment>',
                    'pinned'  => sprintf('<comment>%s stops at an older version</comment>', $usage->manager === PackageUsage::NPM ? 'package.json' : 'composer.json'),
                    'upgrade' => sprintf('<fg=red>new major version: %s</>', PackageUsage::major((string) $latest)),
                    default   => '',
                },
            ]);
        }

        $table->render();
        $this->renderAdvice($output, $package, $manager, $usages, $latest);

        return Command::SUCCESS;
    }

    /**
     * @param list<PackageUsage> $usages
     */
    private function renderAdvice(OutputInterface $output, string $package, string $manager, array $usages, ?string $latest): void
    {
        $count = static fn (string $standing) => count(array_filter($usages, static fn (PackageUsage $usage) => $usage->isDirect() && $usage->standing($latest) === $standing));
        $indirect = count(array_filter($usages, static fn (PackageUsage $usage) => !$usage->isDirect()));

        $output->writeln('');
        $output->writeln(sprintf('%d project(s) use %s.', count($usages), $package));

        if ($count('update') > 0) {
            $output->writeln(sprintf(
                '%d can update within their constraint: %s',
                $count('update'),
                $manager === PackageUsage::COMPOSER ? sprintf('"orchard update --package=%s"', $package) : sprintf('"npm update %s" in each project', $package),
            ));
        }

        if ($count('pinned') > 0) {
            $output->writeln(sprintf('%d require an older version on purpose: change the constraint to update them.', $count('pinned')));
        }

        if ($count('upgrade') > 0) {
            $output->writeln(sprintf('%d need a new major version, which can break things: read its upgrade guide first.', $count('upgrade')));
        }

        if ($indirect > 0) {
            $output->writeln(sprintf('<fg=gray>%d use it only because another package needs it, so their own constraints decide its version.</>', $indirect));
        }
    }
}
