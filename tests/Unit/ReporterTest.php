<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\DTO\AuditResult;
use Orchard\DTO\NpmAuditResult;
use Orchard\DTO\PackageChange;
use Orchard\DTO\Project;
use Orchard\DTO\SecurityFinding;
use Orchard\DTO\StatusResult;
use Orchard\DTO\UpdateResult;
use Orchard\Service\Reporter;
use Orchard\Service\SupportPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

class ReporterTest extends TestCase
{
    public function testHumanUpdateShowsErrorAndBranch(): void
    {
        $text = $this->renderHuman(UpdateResult::failed(
            $this->project(),
            'Composer exited with code 2',
            1.5,
            errorOutput: "Problem 1\n  - requires <foo>",
            branch: 'chore/update',
        ));

        self::assertStringContainsString('Composer exited with code 2', $text);
        self::assertStringContainsString('on branch chore/update', $text);
        self::assertStringContainsString('requires <foo>', $text);
    }

    public function testHumanUpdateFallsBackToStandardOutput(): void
    {
        $text = $this->renderHuman(UpdateResult::failed($this->project(), 'Failed', output: 'printed on stdout'));

        self::assertStringContainsString('printed on stdout', $text);
    }

    public function testHumanUpdateTruncatesLongErrors(): void
    {
        $lines = array_map(static fn (int $n) => "line-$n.", range(1, 25));
        $text  = $this->renderHuman(UpdateResult::failed($this->project(), 'Failed', errorOutput: implode("\n", $lines)));

        self::assertStringContainsString('5 earlier line(s) hidden', $text);
        self::assertStringNotContainsString('line-5.', $text);
        self::assertStringContainsString('line-6.', $text);
        self::assertStringContainsString('line-25.', $text);
    }

    public function testSummaryFormatsFractionalTotalTime(): void
    {
        $text = $this->renderHuman(UpdateResult::success($this->project(), 1.0, ''), 125.7);

        self::assertStringContainsString('Total time: 2m 5s', $text);
    }

    public function testPackageChangesListDirectDependenciesOnly(): void
    {
        $text = $this->renderHuman($this->resultWithChanges());

        self::assertStringContainsString('laravel/framework v12.1.0 → v12.3.0', $text);
        self::assertStringContainsString('acme/new v1.0.0 (added)', $text);
        self::assertStringContainsString('acme/old v2.0.0 (removed)', $text);
        self::assertStringNotContainsString('symfony/console', $text);
        self::assertStringContainsString('1 indirect package change(s), use -v', $text);
    }

    public function testVerbosePackageChangesListEverything(): void
    {
        $text = $this->renderHuman($this->resultWithChanges(), verbosity: OutputInterface::VERBOSITY_VERBOSE);

        self::assertStringContainsString('symfony/console v7.0.0 → v7.1.0', $text);
        self::assertStringNotContainsString('use -v', $text);
    }

    public function testSuccessWithoutPackageChangesSaysSo(): void
    {
        self::assertStringContainsString(
            'no package changes',
            $this->renderHuman(UpdateResult::success($this->project(), 1.0, '')),
        );
        self::assertStringNotContainsString(
            'no package changes',
            $this->renderHuman(UpdateResult::skipped($this->project(), 'DRY_RUN')),
        );
    }

    public function testJsonUpdateIncludesPackageChanges(): void
    {
        $output = new BufferedOutput();
        (new Reporter())->renderUpdateJson($output, [$this->resultWithChanges()], 1.0);

        $changes = json_decode($output->fetch(), true, flags: JSON_THROW_ON_ERROR)['projects'][0]['changes'];

        self::assertCount(4, $changes);
        self::assertSame(
            ['name' => 'laravel/framework', 'from' => 'v12.1.0', 'to' => 'v12.3.0', 'direct' => true, 'manager' => 'composer'],
            $changes[0],
        );
    }

    private function resultWithChanges(): UpdateResult
    {
        return UpdateResult::success($this->project(), 1.0, '', changes: [
            new PackageChange('laravel/framework', 'v12.1.0', 'v12.3.0', true),
            new PackageChange('acme/new', null, 'v1.0.0', true),
            new PackageChange('acme/old', 'v2.0.0', null, true),
            new PackageChange('symfony/console', 'v7.0.0', 'v7.1.0', false),
        ]);
    }

    public function testAuditResults(): void
    {
        $vulnerable = new AuditResult($this->project(), [
            new SecurityFinding('acme/a', 'v1.0', 'high', 'Flaw in <b>', 'CVE-2026-1', '<2.0', 'https://example.com/1'),
        ], ['acme/old' => 'acme/new', 'acme/gone' => null]);

        $text = $this->renderAudit($vulnerable);
        self::assertStringContainsString("✖ app  1 known problem\n\n  Composer   1 problem · 1 high\n    acme/a v1.0\n      HIGH      Flaw in <b>\n", $text);
        self::assertStringContainsString('acme/old is abandoned, use acme/new instead', $text);
        self::assertStringContainsString("acme/gone is abandoned\n", $text);
        self::assertStringNotContainsString('https://example.com/1', $text);

        $verbose = $this->renderAudit($vulnerable, OutputInterface::VERBOSITY_VERBOSE);
        self::assertStringContainsString('CVE-2026-1 · affects <2.0 · https://example.com/1', $verbose);

        self::assertStringContainsString('no known vulnerabilities', $this->renderAudit(new AuditResult($this->project())));
        self::assertStringContainsString('could not be checked', $this->renderAudit(new AuditResult($this->project(), error: 'Offline')));
    }

    public function testAuditShowsMostSevereFindingsUnlessVerbose(): void
    {
        $findings = array_map(
            static fn (int $n) => new SecurityFinding('acme/a', 'v1.0', 'low', "Flaw $n.", null, null, null),
            range(1, 7),
        );
        $result = new AuditResult($this->project(), $findings);

        $text = $this->renderAudit($result);
        self::assertStringContainsString('Flaw 5.', $text);
        self::assertStringNotContainsString('Flaw 6.', $text);
        self::assertStringContainsString('+ 2 more', $text);
        self::assertStringContainsString('Flaw 7.', $this->renderAudit($result, OutputInterface::VERBOSITY_VERBOSE));
    }

    public function testAuditGroupsByPackageAndShortensNpmTitles(): void
    {
        $npm = new NpmAuditResult($this->project(), [
            new SecurityFinding('shell-quote', '1.8.4', 'critical', 'shell-quote: Command injection', 'GHSA-1', null, null),
            new SecurityFinding('shell-quote', '1.8.4', 'high', 'Another flaw', 'GHSA-2', null, null),
        ]);

        $output = new BufferedOutput();
        (new Reporter())->renderAuditResult($output, new AuditResult($this->project()), $npm);

        self::assertStringContainsString(
            "  Composer   no known vulnerabilities\n\n  npm        2 problems · 1 critical · 1 high\n    shell-quote 1.8.4\n      CRITICAL  Command injection\n      HIGH      Another flaw\n",
            str_replace(PHP_EOL, "\n", $output->fetch()),
        );
    }

    private function renderAudit(AuditResult $result, int $verbosity = OutputInterface::VERBOSITY_NORMAL): string
    {
        $output = new BufferedOutput($verbosity);
        (new Reporter())->renderAuditResult($output, $result);

        return str_replace(PHP_EOL, "\n", $output->fetch());
    }

    public function testStatusListsVersionsWithoutSecurityFixes(): void
    {
        $policy = new SupportPolicy(today: '2026-12-15');
        $old    = new Project('old', '/tmp/old', 'v10.0.0', '^8.1', true, true, $policy->laravel('v10.0.0'), $policy->php('^8.1'));
        $new    = new Project('new', '/tmp/new', 'v13.0.0', '^8.3', true, true, $policy->laravel('v13.0.0'), $policy->php('^8.3'));

        $output = new BufferedOutput();
        (new Reporter())->renderStatusHuman($output, [new StatusResult($old, '2.8'), new StatusResult($new, '2.8')]);
        $text = str_replace(PHP_EOL, "\n", $output->fetch());

        self::assertMatchesRegularExpression('~✖ old  Laravel 10 +no security fixes since 4 Feb 2025\n  ✖      PHP 8\.1 +no security fixes since 31 Dec 2025\n~u', $text);
        self::assertStringNotContainsString('✖ new', $text);
        self::assertStringContainsString('PHP versions are the lowest that composer.json allows', $text);

        $output = new BufferedOutput();
        (new Reporter())->renderStatusJson($output, [new StatusResult($old, '2.8')]);
        $json = json_decode($output->fetch(), true, flags: JSON_THROW_ON_ERROR)[0];

        self::assertSame(['10', 'ended', '2025-02-04'], [$json['laravel_support']['version'], $json['laravel_support']['state'], $json['laravel_support']['until']]);
        self::assertSame(SupportPolicy::LOWEST, $json['php_support']['basis']);
    }

    public function testStatusShowsUncommittedFilesAndWhenPackagesWereUpdated(): void
    {
        $project = new Project('app', '/tmp/app', 'v13.0.0', '^8.3', true, false,
            lastCommit: '2026-12-01T10:00:00+00:00',
            packagesUpdated: date('c', time() - 3 * 86400),
            uncommittedFiles: [['path' => 'a.php', 'state' => 'changed'], ['path' => 'b.php', 'state' => 'new']],
        );

        $output = new BufferedOutput();
        (new Reporter())->renderStatusHuman($output, [new StatusResult($project, '2.8')]);
        self::assertMatchesRegularExpression('~\| dirty \(2\) +\| 3 days ago +\|~', $output->fetch());

        $output = new BufferedOutput();
        (new Reporter())->renderStatusJson($output, [new StatusResult($project, '2.8')]);
        $json = json_decode($output->fetch(), true, flags: JSON_THROW_ON_ERROR)[0];

        self::assertSame('2026-12-01T10:00:00+00:00', $json['last_commit']);
        self::assertSame(['path' => 'b.php', 'state' => 'new'], $json['uncommitted_files'][1]);
    }

    public function testStatusListsUpdatesWaitingToBeMerged(): void
    {
        $waiting = new Project('api', '/tmp/api', 'v13.0.0', '^8.3', true, true, pendingUpdates: [
            ['branch' => 'chore/orchard-update-2026-12-15', 'date' => '2026-12-15T10:00:00+00:00', 'pull_request' => 'https://example.com/pull/27'],
        ]);
        $branch = new Project('blog', '/tmp/blog', 'v13.0.0', '^8.3', true, true, pendingUpdates: [
            ['branch' => 'chore/orchard-update-2026-12-14', 'date' => '2026-12-14T10:00:00+00:00', 'pull_request' => null],
        ]);

        $output = new BufferedOutput();
        (new Reporter())->renderStatusHuman($output, [new StatusResult($waiting, '2.8'), new StatusResult($branch, '2.8')]);
        $text = str_replace(PHP_EOL, "\n", $output->fetch());

        self::assertStringContainsString("Updates waiting to be merged\n  ↗ api   https://example.com/pull/27\n  ↗ blog  branch chore/orchard-update-2026-12-14\n", $text);

        $output = new BufferedOutput();
        (new Reporter())->renderStatusJson($output, [new StatusResult($waiting, '2.8')]);
        self::assertSame('https://example.com/pull/27', json_decode($output->fetch(), true)[0]['pending_updates'][0]['pull_request']);
    }

    public function testStatusWithoutProblemsHasNoList(): void
    {
        $output = new BufferedOutput();
        (new Reporter())->renderStatusHuman($output, [new StatusResult($this->project(), '2.8')]);

        self::assertStringNotContainsString('without security fixes', $output->fetch());
    }

    public function testScanSeparatesGitStateFromPath(): void
    {
        $output = new BufferedOutput();
        (new Reporter())->renderScanHuman($output, [new Project('app', '/tmp/app', null, null, true, false)]);

        self::assertStringContainsString('• app [dirty] /tmp/app', $output->fetch());
    }

    public function testJsonUpdateIncludesErrorAndBranch(): void
    {
        $output = new BufferedOutput();
        (new Reporter())->renderUpdateJson($output, [
            UpdateResult::failed($this->project(), 'Failed', errorOutput: "bad byte \xff", branch: 'chore/update'),
            UpdateResult::success($this->project(), 1.0, 'ignored'),
        ], 1.0);

        $projects = json_decode($output->fetch(), true, flags: JSON_THROW_ON_ERROR)['projects'];

        self::assertStringContainsString('bad byte', $projects[0]['error']);
        self::assertSame('chore/update', $projects[0]['branch']);
        self::assertNull($projects[1]['error']);
        self::assertNull($projects[1]['branch']);
    }

    private function renderHuman(
        UpdateResult $result,
        float $totalTime = 1.5,
        int $verbosity = OutputInterface::VERBOSITY_NORMAL,
    ): string {
        $output = new BufferedOutput($verbosity);
        $reporter = new Reporter();
        $reporter->renderUpdateResult($output, $result);
        $reporter->renderUpdateSummary($output, [$result], $totalTime);

        return $output->fetch();
    }

    private function project(): Project
    {
        return new Project('app', '/tmp/app', 'v11.0.0', '^8.2', true, true);
    }
}
