<?php

declare(strict_types=1);

namespace Orchard\Tests\Integration;

use Orchard\Application;
use Orchard\Service\AdvisoryBlock;
use Orchard\Service\ConfigLoader;
use Orchard\Tests\FakesComposer;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Process\Process;

/**
 * Composer refuses to install versions with known vulnerabilities, even if composer.json allows no others.
 */
#[RequiresOperatingSystem('Linux|Darwin')]
class BlockedUpdateTest extends TestCase
{
    use FakesComposer;

    /** Installs acme/old only when told to, and it has two vulnerabilities before and one after */
    private const COMPOSER = <<<'SH'
        if [ "$1" = audit ]; then
            if grep -q '"2.0"' composer.lock; then echo '{"advisories": {"acme/old": [{"title": "B"}]}, "abandoned": {}}'
            elif grep -q '"3.1"' composer.lock; then echo '{"advisories": {"acme/old": [{"title": "A"}, {"title": "B"}]}, "abandoned": {}}'
            else echo '{"advisories": {"acme/old": [{"title": "A"}, {"title": "B"}], "acme/fixable": [{"title": "C"}]}, "abandoned": {}}'; fi
            exit 1
        fi
        echo "$* block=$COMPOSER_POLICY_ADVISORIES_BLOCK" >> ../../calls
        case "$*" in *acme/fixable) sed 's/"3.0"/"3.1"/' composer.lock > lock && mv lock composer.lock; exit 0;; esac
        if [ "$COMPOSER_POLICY_ADVISORIES_BLOCK" != 0 ]; then
            echo '    - Root composer.json requires acme/old ^1.0, found acme/old[v1.0.0, ..., v1.9.0] but these were not loaded, because they are affected by security advisories ("PKSA-1111-2222-3333"). To turn the feature off entirely, you can set "policy.advisories.block" to false.' >&2
            exit 2
        fi
        sed 's/"1.0"/"2.0"/' composer.lock > lock && mv lock composer.lock
        SH;

    public function testFailureSaysWhatIsBlockedAndChangesNothing(): void
    {
        [$exitCode, $project] = $this->update();

        self::assertSame(1, $exitCode);
        self::assertSame('failed', $project['status']);
        self::assertSame(AdvisoryBlock::REASON, $project['reason']);
        self::assertSame(['acme/old'], $project['blocked']);
        self::assertStringContainsString('acme/old ^1.0', $project['error']);
        self::assertStringContainsString('--allow-vulnerable', $project['error']);
        self::assertSame([], $project['changes']);
        // Vulnerable versions are never installed without being asked for
        self::assertStringNotContainsString('block=0', $this->calls());
    }

    public function testAllowingThemReportsTheVulnerabilitiesThatRemain(): void
    {
        [$exitCode, $project] = $this->update(['--allow-vulnerable' => true]);

        self::assertSame(0, $exitCode);
        self::assertSame('success', $project['status']);
        self::assertSame(['before' => 3, 'after' => 1], $project['vulnerabilities']);
        self::assertSame(['acme/old'], $project['blocked']);
    }

    public function testSecurityUpdateFixesWhatItCan(): void
    {
        [$exitCode, $project] = $this->update(['--security' => true]);

        self::assertSame(1, $exitCode);
        self::assertSame('success', $project['status']);
        self::assertSame(['acme/fixable'], $project['packages']);
        self::assertStringContainsString('Still vulnerable: acme/old', $project['warning']);
        self::assertStringContainsString('allows no version without known vulnerabilities of acme/old', $project['warning']);
        self::assertStringNotContainsString('block=0', $this->calls());
    }

    public function testInteractiveUpdateAsksOnceAndDefaultsToNo(): void
    {
        $display = $this->updateInteractively(['app', 'yes', '']);

        self::assertStringContainsString('Install the newest versions that composer.json allows in 1 blocked project(s), although they have known vulnerabilities? [y/N]', $display);
        self::assertStringNotContainsString('Retry', $display);
        self::assertStringNotContainsString('block=0', $this->calls());
    }

    public function testInteractiveUpdateInstallsThemWhenConfirmed(): void
    {
        $display = $this->updateInteractively(['app', 'yes', 'yes']);

        self::assertStringContainsString('3 known vulnerabilities before, 1 now', $display);
        self::assertStringContainsString('1 updated', $display);
        self::assertStringContainsString('0 failed', $display);
    }

    public function testOtherFailuresAreNotMistakenForABlock(): void
    {
        self::assertSame([], AdvisoryBlock::packages('Root composer.json requires acme/old ^9.0, found acme/old[v1.0.0] but it does not match the constraint.'));
    }

    /**
     * @return array{int, array<string, mixed>}
     */
    private function update(array $options = []): array
    {
        $tester   = $this->tester();
        $exitCode = $tester->run(['command' => 'update', '--path' => $this->tmpDir . '/fleet', '--json' => true, ...$options]);

        return [$exitCode, json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['projects'][0]];
    }

    private function updateInteractively(array $answers): string
    {
        $tester = $this->tester();
        $tester->setInputs($answers);
        $tester->run(['command' => 'update', '--path' => $this->tmpDir . '/fleet', '--interactive' => true], ['interactive' => true]);

        return $tester->getDisplay();
    }

    private function tester(): ApplicationTester
    {
        $path = $this->tmpDir . '/fleet/app';
        mkdir($path, 0755, true);
        file_put_contents($path . '/composer.json', '{"require": {"laravel/framework": "^12.0", "acme/old": "^1.0"}}');
        file_put_contents($path . '/composer.lock', '{"packages": [{"name": "acme/old", "version": "1.0"}, {"name": "acme/fixable", "version": "3.0"}]}');

        foreach ([
            ['init'],
            ['add', '.'],
            ['-c', 'user.name=Orchard', '-c', 'user.email=test@orchard.dev', 'commit', '-m', 'Initial'],
        ] as $arguments) {
            (new Process(['git', ...$arguments], $path))->mustRun();
        }

        $this->fakeComposer(self::COMPOSER);

        $application = new Application(new ConfigLoader(null));
        $application->setAutoExit(false);

        return new ApplicationTester($application);
    }

    private function calls(): string
    {
        return (string) file_get_contents($this->tmpDir . '/calls');
    }
}
