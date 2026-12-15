<?php

declare(strict_types=1);

namespace Orchard;

use Orchard\Command\AuditCommand;
use Orchard\Command\OutdatedCommand;
use Orchard\Command\ScanCommand;
use Orchard\Command\SelfUpdateCommand;
use Orchard\Command\ServeCommand;
use Orchard\Command\StatusCommand;
use Orchard\Command\UiCommand;
use Orchard\Command\UpdateCommand;
use Orchard\Service\AuditRunner;
use Orchard\Service\ComposerRunner;
use Orchard\Service\ConfigLoader;
use Orchard\Service\GitBranchManager;
use Orchard\Service\GitGuard;
use Orchard\Service\GitPublisher;
use Orchard\Service\LaravelDetector;
use Orchard\Service\LockFileComparer;
use Orchard\Service\NpmAuditRunner;
use Orchard\Service\NpmUpdater;
use Orchard\Service\OutdatedRunner;
use Orchard\Service\ProjectScanner;
use Orchard\Service\Reporter;
use Orchard\Service\SelfUpdater;
use Orchard\Service\UpdateOrchestrator;
use Orchard\Service\UpdatePlanner;
use Orchard\Service\WorktreeManager;
use Symfony\Component\Console\Application as SymfonyApplication;

class Application extends SymfonyApplication
{
    private const VERSION = '2.3.0';

    public function __construct(?ConfigLoader $configLoader = null)
    {
        parent::__construct('🍃 Orchard', self::VERSION);

        $configLoader ??= new ConfigLoader(self::homeDirectory());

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

        $this->addCommands([
            new ScanCommand($configLoader, $scanner, $reporter),
            new StatusCommand($configLoader, $scanner, $reporter, $composer),
            new UpdateCommand($configLoader, $scanner, $reporter, $orchestrator, $planner, new GitPublisher($gitGuard, $branches, $worktrees), $worktrees, new NpmUpdater(), $npmRunner),
            new OutdatedCommand($configLoader, $scanner, $reporter, $outdated),
            new AuditCommand($configLoader, $scanner, $reporter, $auditRunner, $npmRunner),
            new UiCommand($configLoader, $scanner, $reporter, $orchestrator, $outdated, $auditRunner, $npmRunner),
            new ServeCommand($configLoader, $scanner, $reporter, $outdated, $auditRunner, $npmRunner),
            new SelfUpdateCommand(new SelfUpdater()),
        ]);
    }

    private static function homeDirectory(): ?string
    {
        // USERPROFILE is the Windows equivalent of HOME
        return ($_SERVER['HOME'] ?? null) ?: getenv('HOME') ?: getenv('USERPROFILE') ?: null;
    }
}
