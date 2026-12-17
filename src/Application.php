<?php

declare(strict_types=1);

namespace Orchard;

use Orchard\Command\AuditCommand;
use Orchard\Command\CheckCommand;
use Orchard\Command\OutdatedCommand;
use Orchard\Command\ParkCommand;
use Orchard\Command\ParkedCommand;
use Orchard\Command\ScanCommand;
use Orchard\Command\MenuBarCommand;
use Orchard\Command\ScheduleCommand;
use Orchard\Command\SelfUpdateCommand;
use Orchard\Command\ServeCommand;
use Orchard\Command\StatusCommand;
use Orchard\Command\UiCommand;
use Orchard\Command\UnparkCommand;
use Orchard\Command\UpdateCommand;
use Orchard\Command\UpgradeCommand;
use Orchard\Command\UsesCommand;
use Orchard\Service\AlertDetector;
use Orchard\Service\AuditRunner;
use Orchard\Service\CheckHistory;
use Orchard\Service\ComposerRunner;
use Orchard\Service\ConfigLoader;
use Orchard\Service\FolderSetup;
use Orchard\Service\GitBranchManager;
use Orchard\Service\GitGuard;
use Orchard\Service\GitPublisher;
use Orchard\Service\LaravelDetector;
use Orchard\Service\LockFileComparer;
use Orchard\Service\Notifier;
use Orchard\Service\NpmAuditRunner;
use Orchard\Service\NpmUpdater;
use Orchard\Service\MenuBarInstaller;
use Orchard\Service\OutdatedRunner;
use Orchard\Service\PackageFinder;
use Orchard\Service\ProjectScanner;
use Orchard\Service\Reporter;
use Orchard\Service\Scheduler;
use Orchard\Service\SelfUpdater;
use Orchard\Service\UpdateOrchestrator;
use Orchard\Service\UpdatePlanner;
use Orchard\Service\WorktreeManager;
use Orchard\Ui\Banner;
use Orchard\Ui\Logo;
use Symfony\Component\Console\Application as SymfonyApplication;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Application extends SymfonyApplication
{
    private const VERSION = '2.14.0';

    /** What "orchard" alone suggests. "orchard list" has the others. */
    private const FIRST_STEPS = [
        'status' => 'See the state of all projects',
        'audit'  => 'Find known vulnerabilities',
        'update' => 'Update projects, step by step',
        'ui'     => 'Open the dashboard in the terminal',
        'serve'  => 'Open the dashboard in your browser',
    ];

    public function __construct(?ConfigLoader $configLoader = null)
    {
        parent::__construct(Logo::NAME, self::VERSION);

        $home           = self::homeDirectory();
        $configLoader ??= new ConfigLoader($home);

        $gitGuard     = new GitGuard();
        $branches     = new GitBranchManager();
        $composer     = new ComposerRunner();
        $lockFiles    = new LockFileComparer();
        $scanner      = new ProjectScanner(new LaravelDetector(), $gitGuard);
        $worktrees    = new WorktreeManager($branches);
        $orchestrator = new UpdateOrchestrator($gitGuard, $composer, $branches, $lockFiles, $worktrees);
        $reporter     = new Reporter();
        $auditRunner  = new AuditRunner($lockFiles);
        $npmRunner    = new NpmAuditRunner();
        $outdated     = new OutdatedRunner();
        $planner      = new UpdatePlanner($lockFiles, $auditRunner);
        $notifier     = new Notifier();
        $orchardHome  = $home ?? sys_get_temp_dir();

        $this->addCommands([
            new ParkCommand($configLoader, $scanner),
            new ParkedCommand($configLoader, $scanner),
            new UnparkCommand($configLoader),
            new ScanCommand($configLoader, $scanner, $reporter),
            new StatusCommand($configLoader, $scanner, $reporter, $composer),
            new UpdateCommand($configLoader, $scanner, $reporter, $orchestrator, $planner, new GitPublisher($gitGuard, $branches, $worktrees), $worktrees, new NpmUpdater(), $npmRunner),
            new OutdatedCommand($configLoader, $scanner, $reporter, $outdated),
            new AuditCommand($configLoader, $scanner, $reporter, $auditRunner, $npmRunner),
            new UiCommand($configLoader, $scanner, $reporter, $orchestrator, $outdated, $auditRunner, $npmRunner),
            new ServeCommand($configLoader, $scanner, $reporter, $outdated, $auditRunner, $npmRunner),
            new UsesCommand($configLoader, $scanner, $reporter, new PackageFinder()),
            new UpgradeCommand($configLoader, $scanner, $reporter, $orchestrator, new GitPublisher($gitGuard, $branches, $worktrees), new PackageFinder()),
            new CheckCommand($configLoader, $scanner, $reporter, $auditRunner, $npmRunner, new AlertDetector(), new CheckHistory($orchardHome . '/.orchard/last-check.json'), $notifier),
            new ScheduleCommand($configLoader, new FolderSetup($configLoader, $scanner), new Scheduler($orchardHome), $notifier),
            new MenuBarCommand(new MenuBarInstaller($orchardHome), new Scheduler($orchardHome)),
            new SelfUpdateCommand(new SelfUpdater()),
        ]);
    }

    public function doRun(InputInterface $input, OutputInterface $output): int
    {
        // "orchard" alone. The list of all commands would push the picture off the screen.
        if (
            $input->getFirstArgument() === null
            && !$input->hasParameterOption(['--version', '-V', '--help', '-h'], true)
            && Banner::show($output, self::VERSION)
        ) {
            foreach (self::FIRST_STEPS as $command => $description) {
                $output->writeln(sprintf('  <info>orchard %-7s</info> %s', $command, $description));
            }

            $output->writeln(['', sprintf(
                '  These are only the first steps. <info>orchard list</info> shows %d more commands, such as upgrade and park.',
                $this->countOtherCommands(),
            ), '']);

            return 0;
        }

        return parent::doRun($input, $output);
    }

    /**
     * How many of Orchard's own commands are not among the first steps.
     */
    private function countOtherCommands(): int
    {
        $names = array_keys(array_filter($this->all(), static fn (Command $command) => !$command->isHidden()));

        return count(array_diff($names, array_keys(self::FIRST_STEPS), ['help', 'list', 'completion']));
    }

    private static function homeDirectory(): ?string
    {
        // USERPROFILE is the Windows equivalent of HOME
        return ($_SERVER['HOME'] ?? null) ?: getenv('HOME') ?: getenv('USERPROFILE') ?: null;
    }
}
