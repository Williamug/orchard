<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\Service\ComposerRunner;
use PHPUnit\Framework\TestCase;

class ComposerRunnerTest extends TestCase
{
    public function testUpdateProcessIsConfiguredButNotStarted(): void
    {
        $process = (new ComposerRunner())->createUpdateProcess('/some/project', 300);

        self::assertFalse($process->isStarted());
        self::assertSame('/some/project', $process->getWorkingDirectory());
        self::assertSame(300.0, $process->getTimeout());
        self::assertStringContainsString('--with-all-dependencies', $process->getCommandLine());
    }

    public function testZeroTimeoutMeansNoTimeout(): void
    {
        self::assertNull((new ComposerRunner())->createUpdateProcess('/some/project', 0)->getTimeout());
    }
}
