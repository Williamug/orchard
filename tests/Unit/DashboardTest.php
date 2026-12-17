<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\DTO\AuditResult;
use Orchard\DTO\NpmAuditResult;
use Orchard\DTO\OutdatedResult;
use Orchard\DTO\Project;
use Orchard\DTO\SecurityFinding;
use Orchard\DTO\SupportState;
use Orchard\DTO\SupportStatus;
use Orchard\DTO\UpdateResult;
use Orchard\Service\SupportPolicy;
use Orchard\Ui\Action;
use Orchard\Ui\Dashboard;
use Orchard\Ui\DashboardView;
use Orchard\Ui\Key;
use Orchard\Ui\Line;
use Orchard\Ui\ProjectFilter;
use Orchard\Ui\ProjectRow;
use Orchard\Ui\View;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Formatter\OutputFormatter;

class DashboardTest extends TestCase
{
    private Dashboard $dashboard;

    protected function setUp(): void
    {
        $this->dashboard = new Dashboard(array_map($this->project(...), ['api', 'blog', 'shop']));
    }

    public function testKeysAreParsed(): void
    {
        self::assertSame(
            [Key::UP, Key::DOWN, 'a', 'é', Key::ENTER, Key::PAGE_DOWN, Key::CTRL_C, Key::ESCAPE],
            // Includes an unknown sequence, which is dropped
            Key::parse("\e[A\eOBaé\r\e[6~\e[99~\x03\e"),
        );
    }

    public function testUpdatesApplyToTheHighlightedProjectUnlessOthersAreSelected(): void
    {
        $this->press(Key::DOWN);
        self::assertSame(['blog'], $this->targets());

        $this->press(Key::DOWN, ' ', Key::UP);
        self::assertSame(['shop'], $this->targets());

        // An open project comes first
        $this->press(Key::ENTER);
        self::assertSame(['blog'], $this->targets());
    }

    public function testSelectAllAppliesToTheSearch(): void
    {
        $this->press('/', 'O', Key::ENTER, 'a');
        self::assertSame(['blog', 'shop'], $this->targets());

        $this->press('a');
        self::assertSame(['blog'], $this->targets());

        $this->press(Key::ESCAPE);
        self::assertCount(3, $this->dashboard->visibleRows());
    }

    public function testFilterShowsMatchingProjects(): void
    {
        $blog = $this->project('blog');
        $this->dashboard->checked($blog, $this->audit($blog));

        $this->press('f');
        self::assertSame(['blog'], $this->targets());
        self::assertStringContainsString('Show: Vulnerable   1 of 3', $this->render());

        // Together with the search
        $this->press('/', 'x', Key::ENTER);
        self::assertStringContainsString('No project matches', $this->render());

        $this->press(Key::ESCAPE);
        self::assertCount(3, $this->dashboard->visibleRows());

        $this->press('F');
        self::assertSame(ProjectFilter::UNKNOWN, $this->dashboard->filter);
    }

    public function testEachFilter(): void
    {
        $old = new SupportStatus('Laravel', '10', SupportState::ENDED);
        $row = new ProjectRow(new Project('api', '/api', 'v10.0', '^8.2', true, false, pendingUpdates: [['branch' => 'x']], laravelSupport: $old));
        $row->outdated = OutdatedResult::success('api', '/api', [['name' => 'acme/lib']]);
        $row->audit    = new AuditResult($row->project, [], [], 'offline');
        $clean = new ProjectRow($this->project('blog'));

        foreach (ProjectFilter::cases() as $filter) {
            self::assertSame($filter !== ProjectFilter::VULNERABLE, $filter->matches($row), $filter->name);
            self::assertSame($filter === ProjectFilter::ALL, $filter->matches($clean), $filter->name);
        }
    }

    public function testHighlightedProjectStaysWhenResultsChangeTheList(): void
    {
        $api  = $this->project('api');
        $shop = $this->project('shop');
        $this->dashboard->checked($shop, $this->audit($shop));
        $this->press('f');
        self::assertSame(['shop'], $this->targets());

        // Comes first in the list
        $this->dashboard->checked($api, $this->audit($api));
        $this->dashboard->settle();
        self::assertSame(['shop'], $this->targets());

        // An open page stays, even while the project is checked again
        $this->press(Key::ENTER);
        $this->dashboard->row($shop)->audit = null;
        $this->dashboard->settle();
        self::assertSame(['shop'], $this->targets());
        self::assertStringContainsString('Checking…', $this->render());
    }

    public function testVulnerabilitiesCanBeFilteredAndSearched(): void
    {
        $api = $this->project('api');
        $this->dashboard->checked($api, new AuditResult($api, [
            new SecurityFinding('acme/lib', '1.0', 'critical', 'Takes over', 'CVE-1', null, null),
            new SecurityFinding('acme/lib', '1.0', 'low', 'Leaks a name', 'CVE-2', null, null),
            new SecurityFinding('other/tool', '2.0', 'low', 'Is slow', 'CVE-3', null, null),
        ], []));
        $this->press(Key::ENTER);
        $shown = function (): array {
            preg_match_all('/CVE-\d/', $this->render(height: 30), $ids);

            return $ids[0];
        };
        self::assertSame(['CVE-1', 'CVE-2', 'CVE-3'], $shown());

        $this->press('f', 'f');
        self::assertSame(['CVE-2', 'CVE-3'], $shown());
        $this->press('p');
        self::assertSame(['CVE-2'], $shown());
        self::assertStringContainsString('Severity: low   Package: acme/lib   1 of 3', $this->render());

        // The first press shows everything again, and only the second one leaves
        $this->press(Key::ESCAPE);
        self::assertSame(['CVE-1', 'CVE-2', 'CVE-3'], $shown());

        // Words in any order, from all columns. Letters do nothing else.
        self::assertNull($this->press('/', ...str_split('slow OTHER')));
        self::assertSame(['CVE-3'], $shown());
        $this->press('u', Key::ENTER);
        self::assertStringContainsString('No vulnerability matches', $this->render());

        $this->press(Key::ESCAPE, Key::ESCAPE);
        self::assertSame(View::LIST, $this->dashboard->view);

        // Starts over on the next page
        $this->press(Key::ENTER);
        self::assertFalse($this->dashboard->findings->isActive());
    }

    public function testLettersDoNothingElseWhileSearching(): void
    {
        self::assertNull($this->press('/', 'q', 'u'));
        self::assertSame('qu', $this->dashboard->search);
        self::assertSame([], $this->targets());
        self::assertNull($this->press(Key::ENTER, ' ', Key::ENTER));
        self::assertSame(View::LIST, $this->dashboard->view);
    }

    public function testUpdateMustBeConfirmed(): void
    {
        self::assertSame(Action::PREVIEW_UPDATE, $this->press('u'));

        $this->dashboard->confirm([UpdateResult::dryRun($this->project('api'))]);
        self::assertNull($this->press(Key::ESCAPE));
        self::assertSame(View::LIST, $this->dashboard->view);

        $this->dashboard->confirm([UpdateResult::dryRun($this->project('api'))]);
        self::assertSame(Action::START_UPDATE, $this->press(Key::ENTER));
    }

    public function testCannotConfirmWhenEverythingIsSkipped(): void
    {
        $this->dashboard->confirm([UpdateResult::skipped($this->project('api'), 'DIRTY_GIT')]);

        self::assertNull($this->press('y'));
        self::assertStringContainsString('uncommitted changes', $this->render());
        self::assertNull($this->press(Key::ENTER));
        self::assertSame(View::LIST, $this->dashboard->view);
    }

    public function testStoppingAnUpdateTakesTwoPresses(): void
    {
        $this->dashboard->updateStarted(1);

        self::assertNull($this->press('q', 'u', Key::ENTER, Key::CTRL_C));
        self::assertStringContainsString('Press Ctrl+C again', $this->render());
        self::assertSame(Action::STOP_UPDATE, $this->press(Key::CTRL_C));
    }

    public function testClosedTerminalStopsEverything(): void
    {
        self::assertSame(Action::QUIT, $this->press(Key::CLOSED));

        $this->dashboard->updateStarted(1);
        self::assertSame(Action::STOP_UPDATE, $this->press(Key::CLOSED));
    }

    public function testFailedProjectsStaySelected(): void
    {
        $this->press('a');
        $this->dashboard->updated(UpdateResult::success($this->project('api'), 1.0, ''));
        $this->dashboard->updated(UpdateResult::failed($this->project('blog'), 'Check failed: test', errorOutput: 'Broken'));
        $this->dashboard->updated(UpdateResult::success($this->project('shop'), 1.0, ''));

        self::assertSame(['blog'], $this->targets());
    }

    public function testListShowsWhatIsKnownSoFar(): void
    {
        $api = $this->project('api');
        $this->dashboard->checked($api, $this->audit($api));
        $this->dashboard->checked($this->project('blog'), OutdatedResult::failed('blog', '/blog', 'Not installed'));

        $screen = $this->render();

        self::assertMatchesRegularExpression('~› ◻ api +v12\.0 +clean +… +1 \(high\)~u', $screen);
        self::assertMatchesRegularExpression('~blog +v12\.0 +clean +unknown +…~u', $screen);
        self::assertStringContainsString('1 vulnerable', $screen);
    }

    public function testNpmFindingsCountInTheListAndHaveTheirOwnSection(): void
    {
        $api = $this->project('api');
        $this->dashboard->rows[0]->checksNpm = true;
        $this->dashboard->rows[1]->checksNpm = true;
        $this->dashboard->checked($api, $this->audit($api));

        // Composer's finding is shown while npm is still checking
        self::assertMatchesRegularExpression('~› ◻ api +v12\.0 +clean +… +1 \(high\)~u', $this->render());

        $this->dashboard->checked($api, new NpmAuditResult($api, [
            new SecurityFinding('shell-quote', '1.8.4', 'critical', 'Command injection', 'GHSA-1', null, null),
        ]));
        $blog = $this->project('blog');
        $this->dashboard->checked($blog, new AuditResult($blog));
        $this->dashboard->checked($blog, new NpmAuditResult($blog, notChecked: 'not checked, because it uses yarn.lock. Only npm is supported.'));

        $screen = $this->render();
        self::assertMatchesRegularExpression('~api +v12\.0 +clean +… +2 \(critical\)~u', $screen);
        self::assertMatchesRegularExpression('~blog +v12\.0 +clean +… +none~u', $screen);

        $this->press(Key::ENTER);
        $details = $this->render(height: 30);
        self::assertStringContainsString('Vulnerable Composer packages  1', $details);
        self::assertStringContainsString("Vulnerable npm packages  1\n  critical  shell-quote 1.8.4  GHSA-1", $details);
        self::assertStringContainsString('Fix these with "npm audit fix"', $details);

        $this->press(Key::ESCAPE, Key::DOWN, Key::ENTER);
        self::assertStringContainsString('Not checked, because it uses yarn.lock.', $this->render(height: 30));
    }

    public function testDetailsShowActivityAndUncommittedFiles(): void
    {
        $this->dashboard->rows[0]->project = new Project('api', '/api', 'v12.0.0', '^8.2', true, false,
            lastCommit: date('c', time() - 2 * 86400),
            packagesUpdated: null,
            uncommittedFiles: [['path' => 'routes/web.php', 'state' => 'changed'], ['path' => 'old.php', 'state' => 'deleted']],
        );

        self::assertMatchesRegularExpression('~› ◻ api +v12\.0\.0 +dirty \(2\)~u', $this->render());

        $this->press(Key::ENTER);
        $screen = $this->render(height: 30);

        self::assertStringContainsString('Last commit 2 days ago   Packages updated never', $screen);
        self::assertStringContainsString("Uncommitted files  2\n  changed   routes/web.php\n  deleted   old.php", $screen);
    }

    public function testAWaitingUpdateIsMarkedAndExplained(): void
    {
        $this->dashboard->rows[0]->project = new Project('api', '/api', 'v12.0.0', '^8.2', true, true, pendingUpdates: [
            ['branch' => 'chore/orchard-update-2026-12-15', 'date' => '2026-12-15T10:00:00+00:00', 'pull_request' => 'https://example.com/pull/27'],
        ]);

        self::assertMatchesRegularExpression('~› ◻ api +v12\.0\.0 +clean ↗~u', $this->render());

        $this->press(Key::ENTER);
        $screen = $this->render(height: 30);

        self::assertStringContainsString('↗ An update waits to be merged: https://example.com/pull/27', $screen);
        self::assertStringContainsString('The checks below are without it.', $screen);
    }

    public function testDetailsShowSupportStatus(): void
    {
        $policy = new SupportPolicy(today: '2026-12-15');
        $this->dashboard->rows[0]->project = new Project('api', '/api', 'v12.0.0', '^8.2', true, true, $policy->laravel('v12.0.0'), $policy->php('^8.2'));
        $this->press(Key::ENTER);

        $screen = $this->render(height: 30);

        self::assertStringContainsString('Laravel 12   security fixes only, until 24 Feb 2027', $screen);
        self::assertStringContainsString('PHP 8.2      security fixes only, until 31 Dec 2026 (the lowest version composer.json allows)', $screen);
    }

    public function testComposerAndNpmCanBeTurnedOffButNotBoth(): void
    {
        $dashboard = new Dashboard([$this->project('api')], npm: true);
        $dashboard->confirm([UpdateResult::dryRun($this->project('api'))]);
        $this->dashboard = $dashboard;

        self::assertStringContainsString('◼ 1 Composer packages   ◼ 2 npm packages', $this->render());

        self::assertSame(Action::CHANGE_MANAGERS, $dashboard->handleKey('1'));
        self::assertFalse($dashboard->updateComposer);
        // npm is the only one left
        self::assertNull($dashboard->handleKey('2'));
        self::assertTrue($dashboard->updateNpm);
        self::assertStringContainsString('◻ 1 Composer packages   ◼ 2 npm packages', $this->render());

        self::assertSame(Action::CHANGE_MANAGERS, $dashboard->handleKey('1'));
        self::assertSame(Action::CHANGE_MANAGERS, $dashboard->handleKey('2'));
        self::assertSame([true, false], [$dashboard->updateComposer, $dashboard->updateNpm]);
    }

    public function testNoChoiceWithoutNpm(): void
    {
        $this->dashboard->confirm([UpdateResult::dryRun($this->project('api'))]);

        self::assertStringNotContainsString('Composer packages', $this->render());
        self::assertNull($this->dashboard->handleKey('1'));
    }

    public function testDetails(): void
    {
        $api = $this->project('api');
        $this->dashboard->checked($api, $this->audit($api));
        $this->dashboard->checked($api, OutdatedResult::success('api', '/api', [
            ['name' => 'acme/major', 'version' => '1.0', 'latest' => '2.0', 'latest-status' => 'update-possible'],
        ]));
        $this->press(Key::ENTER);

        $screen = $this->render(height: 30);

        self::assertStringContainsString('acme/lib 1.0  CVE-1', $screen);
        self::assertStringContainsString('1.0 → 2.0  outside your version constraint', $screen);
        self::assertStringContainsString('old/pkg  use new/pkg', $screen);
    }

    public function testScrollingStopsAtTheEnd(): void
    {
        $api = $this->project('api');
        $this->dashboard->checked($api, $this->audit($api));
        $this->press(Key::ENTER, Key::END);

        self::assertStringContainsString('old/pkg', $this->render(height: 10));

        // Moves at once, instead of first undoing presses beyond the end
        $before = $this->render(height: 10);
        $this->press(Key::UP);
        self::assertNotSame($before, $this->render(height: 10));
    }

    /**
     * @param \Closure(Dashboard): mixed $prepare
     */
    #[DataProvider('views')]
    public function testEveryViewFitsTheScreen(\Closure $prepare): void
    {
        $prepare($this->dashboard);

        foreach ([[60, 10], [80, 24], [200, 50]] as [$width, $height]) {
            $lines = explode("\n", $this->render($width, $height));

            self::assertCount($height, $lines);
            self::assertLessThanOrEqual($width, max(array_map(mb_strwidth(...), $lines)));
        }
    }

    public static function views(): array
    {
        $long    = str_repeat('very long 日本語 ', 40);
        $project = new Project($long, '/api', $long, $long, true, true);
        $failed  = UpdateResult::failed($project, $long, errorOutput: $long . "\n" . str_repeat('x', 500));

        return [
            'list'    => [static fn (Dashboard $d) => $d->rows[0]->project = $project],
            'details' => [static function (Dashboard $d) use ($project, $failed): void {
                $d->rows[0]->project = $project;
                $d->rows[0]->update  = $failed;
                $d->handleKey(Key::ENTER);
            }],
            'filtered list' => [static function (Dashboard $d) use ($long): void {
                $d->search = $long;
                $d->filter = ProjectFilter::UNSUPPORTED;
            }],
            'filtered details' => [static function (Dashboard $d) use ($project, $long): void {
                $d->rows[0]->project = $project;
                $d->rows[0]->audit   = new AuditResult($project, array_fill(0, 60, new SecurityFinding($long, $long, 'high', $long, $long, null, $long)), []);
                $d->handleKey(Key::ENTER);
                $d->handleKey('f');
            }],
            'confirm' => [static fn (Dashboard $d) => $d->confirm([UpdateResult::dryRun($project), $failed])],
            'update'  => [static function (Dashboard $d) use ($failed): void {
                $d->updateStarted(1);
                $d->updated($failed);
            }],
        ];
    }

    #[TestWith([80, 'q quit'])]
    #[TestWith([60, 'q quit'])]
    #[TestWith([92, 'q quit'])]
    #[TestWith([60, 'esc back', true])]
    #[TestWith([80, 'esc back', true])]
    public function testKeyHelpIsNotCutOff(int $width, string $last, bool $open = false): void
    {
        if ($open) {
            $this->press(Key::ENTER);
        }

        self::assertStringEndsWith($last, $this->render($width));
    }

    public function testTooSmallScreen(): void
    {
        self::assertStringContainsString('Needs at least', $this->render(40, 5));
    }

    public function testUntrustedTextCannotControlTheTerminal(): void
    {
        $line = (new OutputFormatter(true))->format(Line::format(80, "a\e]0;title\x07\u{9B}2J<error>b</error>\xFF\\"));

        self::assertDoesNotMatchRegularExpression('~[\x00-\x1F\x7F-\x{9F}]~u', $line);
        self::assertStringContainsString('<error>b</error>', $line);
    }

    private function press(string ...$keys): ?Action
    {
        $action = null;

        foreach ($keys as $key) {
            $action = $this->dashboard->handleKey($key);
        }

        return $action;
    }

    /**
     * @return list<string>
     */
    private function targets(): array
    {
        return array_column(array_column($this->dashboard->targets(), 'project'), 'name');
    }

    private function render(int $width = 100, int $height = 20): string
    {
        return (string) (new OutputFormatter())->format(
            implode("\n", (new DashboardView())->render($this->dashboard, $width, $height)),
        );
    }

    private function project(string $name): Project
    {
        return new Project($name, '/' . $name, 'v12.0', '^8.2', true, true);
    }

    private function audit(Project $project): AuditResult
    {
        return new AuditResult(
            $project,
            [new SecurityFinding('acme/lib', '1.0', 'high', 'Some flaw', 'CVE-1', '<2.0', 'https://example.com')],
            ['old/pkg' => 'new/pkg'],
        );
    }
}
