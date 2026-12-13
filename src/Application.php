<?php

declare(strict_types=1);

namespace Orchard;

use Orchard\Command\AuditCommand;
use Orchard\Command\OutdatedCommand;
use Orchard\Command\ScanCommand;
use Orchard\Command\SelfUpdateCommand;
use Orchard\Command\StatusCommand;
use Orchard\Command\UpdateCommand;
use Orchard\Service\AuditRunner;
use Orchard\Service\ComposerRunner;
use Orchard\Service\ConfigLoader;
use Orchard\Service\GitBranchManager;
use Orchard\Service\GitGuard;
use Orchard\Service\LaravelDetector;
use Orchard\Service\LockFileComparer;
use Orchard\Service\OutdatedRunner;
use Orchard\Service\ProjectScanner;
use Orchard\Service\ProjectSelector;
use Orchard\Service\Reporter;
use Orchard\Service\SelfUpdater;
use Orchard\Service\UpdateOrchestrator;
use Symfony\Component\Console\Application as SymfonyApplication;

class Application extends SymfonyApplication
{
    private const VERSION = '1.1.0';

    public function __construct(?ConfigLoader $configLoader = null)
    {
        parent::__construct('🍃 Orchard', self::VERSION);

        $configLoader ??= new ConfigLoader(self::homeDirectory());

        $gitGuard     = new GitGuard();
        $composer     = new ComposerRunner();
        $lockFiles    = new LockFileComparer();
        $scanner      = new ProjectScanner(new LaravelDetector(), $gitGuard);
        $orchestrator = new UpdateOrchestrator($gitGuard, $composer, new GitBranchManager(), $lockFiles);
        $reporter     = new Reporter();

        $this->addCommands([
            new ScanCommand($configLoader, $scanner, $reporter),
            new StatusCommand($configLoader, $scanner, $reporter, $composer),
            new UpdateCommand($configLoader, $scanner, $reporter, $orchestrator, new ProjectSelector()),
            new OutdatedCommand($configLoader, $scanner, $reporter, new OutdatedRunner()),
            new AuditCommand($configLoader, $scanner, $reporter, new AuditRunner($lockFiles)),
            new SelfUpdateCommand(new SelfUpdater()),
        ]);
    }

    private static function homeDirectory(): ?string
    {
        // USERPROFILE is the Windows equivalent of HOME
        return ($_SERVER['HOME'] ?? null) ?: getenv('HOME') ?: getenv('USERPROFILE') ?: null;
    }
}
