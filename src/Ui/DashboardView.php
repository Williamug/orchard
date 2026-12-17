<?php

declare(strict_types=1);

namespace Orchard\Ui;

use Orchard\DTO\PackageChange;
use Orchard\DTO\Project;
use Orchard\DTO\SecurityFinding;
use Orchard\DTO\SupportState;
use Orchard\DTO\SupportStatus;
use Orchard\Service\SupportPolicy;
use Orchard\DTO\UpdateResult;
use Orchard\DTO\UpdateStatus;
use Orchard\Service\NpmUpdater;
use Orchard\Service\RelativeTime;

/**
 * Turns the state into the lines of a screen.
 */
class DashboardView
{
    private const MIN_WIDTH  = 60;
    private const MIN_HEIGHT = 10;

    private const GRAY   = 'fg=gray';
    private const GREEN  = 'fg=green';
    private const YELLOW = 'fg=yellow';
    private const RED    = 'fg=red';
    private const CYAN   = 'fg=cyan';
    private const BOLD   = 'options=bold';

    // Widths of the columns after the name
    private const COLUMNS = ['Laravel' => 11, 'Git' => 13, 'Outdated' => 10, 'Vulnerable' => 16];

    // Uncommitted files listed on a project's page
    private const MAX_FILES = 20;

    /**
     * @return list<string> One line per row, with formatting tags
     */
    public function render(Dashboard $dashboard, int $width, int $height, int $remainingChecks = 0): array
    {
        if ($width < self::MIN_WIDTH || $height < self::MIN_HEIGHT) {
            return [Line::format($width, sprintf('Needs at least %d × %d characters', self::MIN_WIDTH, self::MIN_HEIGHT))];
        }

        $space = $height - 5;
        $body  = match ($dashboard->view) {
            View::LIST    => $this->listBody($dashboard, $width, $space),
            View::DETAILS => $this->detailsBody($dashboard, $width, $space),
            View::CONFIRM => $this->scrolled($dashboard, $this->confirmation($dashboard, $width), $space),
            View::UPDATE  => $this->scrolled($dashboard, $this->progress($dashboard, $width), $space),
        };

        return [
            $this->title($dashboard, $width, $remainingChecks),
            '',
            ...array_pad($body, $space, ''),
            '',
            $dashboard->message !== null ? Line::format($width, [' ' . $dashboard->message, self::YELLOW]) : '',
            Line::format($width, [' ' . $this->keys($dashboard, $width), self::GRAY]),
        ];
    }

    private function title(Dashboard $dashboard, int $width, int $remainingChecks): string
    {
        $vulnerable = count(array_filter($dashboard->rows, static fn (ProjectRow $row) => $row->vulnerableCount() > 0));
        $selected   = count(array_filter($dashboard->rows, static fn (ProjectRow $row) => $row->selected));

        return Line::format(
            $width,
            [' ' . Logo::LEAF, Logo::STYLE],
            [' Orchard', self::BOLD],
            [sprintf('  %d project(s)', count($dashboard->rows)), self::GRAY],
            [$vulnerable > 0 ? sprintf('  %d vulnerable', $vulnerable) : '', self::RED],
            [$selected > 0 ? sprintf('  %d selected', $selected) : '', self::CYAN],
            [$remainingChecks > 0 ? sprintf('  %d check(s) left…', $remainingChecks) : '', self::GRAY],
        );
    }

    /**
     * @return list<string>
     */
    private function listBody(Dashboard $dashboard, int $width, int $space): array
    {
        $rows      = $dashboard->visibleRows();
        $longest   = max([0, ...array_map(static fn (ProjectRow $row) => mb_strwidth($row->project->name), $dashboard->rows)]);
        // Long names make room for the result of an update
        $reserved  = array_filter(array_column($dashboard->rows, 'update')) !== [] ? 18 : 8;
        $nameWidth = max(7, min($longest, $width - array_sum(self::COLUMNS) - $reserved)) + 2;

        $header = '';
        foreach (self::COLUMNS as $title => $columnWidth) {
            $header .= Line::cell($title, $columnWidth);
        }

        $lines = [Line::format($width, [str_repeat(' ', 5) . Line::cell('Project', $nameWidth) . $header, self::GRAY])];

        if ($dashboard->searching || $dashboard->search !== '' || $dashboard->filter !== ProjectFilter::ALL) {
            array_unshift($lines, $this->filterLine(
                $width,
                $dashboard->filter !== ProjectFilter::ALL ? ['Show' => $dashboard->filter->value] : [],
                $dashboard->search,
                $dashboard->searching,
                count($rows),
                count($dashboard->rows),
            ));
        }

        if ($rows === []) {
            return [...$lines, Line::format($width, ['     No project matches', self::GRAY])];
        }

        $space -= count($lines);
        // Keeps the cursor near the middle of long lists
        $first  = max(0, min($dashboard->cursor - intdiv($space, 2), count($rows) - $space));

        foreach (array_slice($rows, $first, $space) as $index => $row) {
            $isCurrent = $first + $index === $dashboard->cursor;

            $lines[] = Line::format(
                $width,
                [$isCurrent ? ' › ' : '   ', self::CYAN],
                [$row->selected ? '◼ ' : '◻ ', $row->selected ? self::CYAN : self::GRAY],
                [Line::cell($row->project->name, $nameWidth), $isCurrent ? self::BOLD : ''],
                [Line::cell($row->project->laravelVersion ?? '–', self::COLUMNS['Laravel']), $this->supportStyle($row->project->laravelSupport)],
                $this->gitCell($row->project),
                $this->outdatedCell($row),
                $this->vulnerableCell($row),
                $this->updateCell($row->update),
            );
        }

        return $lines;
    }

    /**
     * What is shown, such as " Severity: high   Search: guzzle   2 of 80"
     *
     * @param array<string, string> $filters By name
     */
    private function filterLine(int $width, array $filters, string $search, bool $searching, int $shown, int $all): string
    {
        $parts = [];

        foreach ($filters as $name => $value) {
            array_push($parts, [sprintf(' %s: ', $name), self::CYAN], $value . '  ');
        }

        if ($searching || $search !== '') {
            array_push($parts, [' Search: ', self::CYAN], $search . ($searching ? '▏' : '') . '  ');
        }

        return Line::format($width, ...[...$parts, [sprintf(' %d of %d', $shown, $all), self::GRAY]]);
    }

    /**
     * A project's page, or only its vulnerabilities while they are filtered.
     *
     * @return list<string>
     */
    private function detailsBody(Dashboard $dashboard, int $width, int $space): array
    {
        $row    = $dashboard->current();
        $filter = $dashboard->findings;

        if ($row === null || (!$dashboard->searching && !$filter->isActive())) {
            return $this->scrolled($dashboard, $this->details($row, $width), $space);
        }

        $all   = [...$row->audit->findings ?? [], ...$row->npm->findings ?? []];
        $fixed = [
            Line::format($width, ['  ' . $row->project->name, self::BOLD], ['  ' . $row->project->path, self::GRAY]),
            $this->filterLine(
                $width,
                array_filter(['Severity' => $filter->severity, 'Package' => $filter->package], static fn (?string $value) => $value !== null),
                $filter->search,
                $dashboard->searching,
                count(array_filter($all, $filter->matches(...))),
                count($all),
            ),
            '',
        ];

        return [...$fixed, ...$this->scrolled($dashboard, $this->allVulnerabilities($row, $width, $filter), $space - count($fixed))];
    }

    /**
     * Red without security fixes, yellow with only security fixes or when they end soon.
     */
    private function supportStyle(?SupportStatus $support): string
    {
        return match (true) {
            $support === null                                                  => '',
            $support->state === SupportState::ENDED                            => self::RED,
            $support->endsSoon || $support->state === SupportState::SECURITY => self::YELLOW,
            default           => '',
        };
    }

    /**
     * @return array{string, string}
     */
    private function gitCell(Project $project): array
    {
        [$text, $style] = match (true) {
            !$project->isGitRepo  => ['no git', self::RED],
            !$project->isGitClean => ['dirty' . ($project->uncommittedFiles !== null ? sprintf(' (%d)', count($project->uncommittedFiles)) : ''), self::YELLOW],
            default               => ['clean', self::GREEN],
        };

        // An update waits to be merged: the project's page says where
        if ($project->pendingUpdates !== []) {
            $text .= ' ↗';
        }

        return [Line::cell($text, self::COLUMNS['Git']), $style];
    }

    /**
     * @return array{string, string}
     */
    private function outdatedCell(ProjectRow $row): array
    {
        [$text, $style] = match (true) {
            $row->outdated === null          => ['…', self::GRAY],
            $row->outdated->failed           => ['unknown', self::GRAY],
            $row->outdated->packages === []  => ['none', self::GREEN],
            default                          => [(string) count($row->outdated->packages), self::YELLOW],
        };

        return [Line::cell($text, self::COLUMNS['Outdated']), $style];
    }

    /**
     * @return array{string, string}
     */
    private function vulnerableCell(ProjectRow $row): array
    {
        // Composer and npm together: the number of packages, and the worst severity
        $worst = $row->worstSeverity();

        [$text, $style] = match (true) {
            $worst !== null                                                 => [sprintf('%d (%s)', $row->vulnerableCount(), $worst), self::RED],
            $row->audit === null || ($row->checksNpm && $row->npm === null) => ['…', self::GRAY],
            $row->audit->error !== null || $row->npm?->error !== null       => ['unknown', self::GRAY],
            default                                                         => ['none', self::GREEN],
        };

        return [Line::cell($text, self::COLUMNS['Vulnerable']), $style];
    }

    /**
     * @return array{string, string}
     */
    private function updateCell(?UpdateResult $result): array
    {
        return match ($result?->status) {
            null                  => ['', ''],
            UpdateStatus::SUCCESS => ['✔ updated', self::GREEN],
            UpdateStatus::SKIPPED => ['⚠ skipped', self::YELLOW],
            UpdateStatus::FAILED  => ['✖ failed', self::RED],
        };
    }

    /**
     * @return list<string>
     */
    private function details(?ProjectRow $row, int $width): array
    {
        if ($row === null) {
            return [];
        }

        $project = $row->project;
        $lines   = [
            Line::format($width, ['  ' . $project->name, self::BOLD], ['  ' . $project->path, self::GRAY]),
            Line::format($width, sprintf('  Laravel %s   PHP %s   Git ', $project->laravelVersion ?? '–', $project->phpConstraint ?? '–'), $this->gitCell($project)),
        ];

        foreach ([$project->laravelSupport, $project->phpSupport] as $support) {
            if ($support !== null) {
                $lines[] = Line::format(
                    $width,
                    ['  ' . Line::cell($support->product . ' ' . $support->version, 13), $this->supportStyle($support)],
                    [$support->describe() . ($support->basis === SupportPolicy::LOWEST ? ' (the lowest version composer.json allows)' : ''), self::GRAY],
                );
            }
        }

        if ($project->lastCommit !== null) {
            $lines[] = Line::format(
                $width,
                ['  Last commit ', self::GRAY],
                (string) RelativeTime::since($project->lastCommit),
                ['   Packages updated ', self::GRAY],
                RelativeTime::since($project->packagesUpdated) ?? 'never',
            );
        }

        if ($project->pendingUpdates !== []) {
            $update = $project->pendingUpdates[0];
            $lines[] = '';
            $lines[] = Line::format($width, ['  ↗ An update waits to be merged: ', self::CYAN], $update['pull_request'] ?? $update['branch']);
            $lines[] = Line::format($width, ['    The checks below are without it. Merge it and pull to see its result.', self::GRAY]);
        }

        $lines[] = '';

        if (($project->uncommittedFiles ?? []) !== []) {
            $lines[] = $this->heading('Uncommitted files', count($project->uncommittedFiles), $width);

            foreach (array_slice($project->uncommittedFiles, 0, self::MAX_FILES) as $file) {
                $lines[] = Line::format($width, ['  ' . Line::cell($file['state'], 10), self::YELLOW], $file['path']);
            }

            if (count($project->uncommittedFiles) > self::MAX_FILES) {
                $lines[] = Line::format($width, [sprintf('  and %d more', count($project->uncommittedFiles) - self::MAX_FILES), self::GRAY]);
            }

            $lines[] = '';
        }

        if ($row->update !== null) {
            $lines = [...$lines, Line::format($width, ['  Last update', self::CYAN]), ...$this->result($row->update, $width), ''];
        }

        $lines   = [...$lines, ...$this->allVulnerabilities($row, $width)];
        $isKnown = $row->outdated !== null && !$row->outdated->failed;
        $lines[] = '';
        $lines[] = $this->heading('Outdated packages', $isKnown ? count($row->outdated->packages) : null, $width);

        if ($row->outdated === null) {
            $lines[] = Line::format($width, ['  Checking…', self::GRAY]);
        } elseif ($row->outdated->failed) {
            array_push($lines, ...$this->paragraph($row->outdated->errorOutput, $width, self::RED));
        }

        foreach ($row->outdated?->packages ?? [] as $package) {
            $isMajor = ($package['latest-status'] ?? '') === 'update-possible';

            $lines[] = Line::format(
                $width,
                '  ' . Line::cell($package['name'], 32) . ' ' . ($package['version'] ?? '?') . ' → ',
                [$package['latest'] ?? '?', $isMajor ? self::YELLOW : self::GREEN],
                [$isMajor ? '  outside your version constraint' : '', self::GRAY],
            );
        }

        if (($row->audit?->abandoned ?? []) !== []) {
            $lines[] = '';
            $lines[] = $this->heading('Abandoned packages', count($row->audit->abandoned), $width);

            foreach ($row->audit->abandoned as $package => $replacement) {
                $lines[] = Line::format($width, '  ' . $package, [$replacement ? '  use ' . $replacement : '', self::GRAY]);
            }
        }

        return $lines;
    }

    /**
     * Those of Composer, and those of npm if it checks the project.
     *
     * @return list<string>
     */
    private function allVulnerabilities(ProjectRow $row, int $width, ?FindingFilter $filter = null): array
    {
        $lines = $this->vulnerabilities('Vulnerable Composer packages', $row->audit?->findings, $row->audit?->error, $width, $filter);

        if (!$row->checksNpm) {
            return $lines;
        }

        $lines[] = '';

        if ($row->npm !== null && !$row->npm->checked()) {
            $lines[] = $this->heading('Vulnerable npm packages', null, $width);

            return [...$lines, ...$this->paragraph(ucfirst((string) $row->npm->notChecked), $width, self::GRAY)];
        }

        $lines = [...$lines, ...$this->vulnerabilities('Vulnerable npm packages', $row->npm?->findings, $row->npm?->error, $width, $filter)];

        if ($row->npm?->findings !== null && $row->npm->findings !== []) {
            array_push($lines, ...$this->paragraph('Orchard updates Composer packages only. Fix these with "npm audit fix" in the project.', $width, self::GRAY));
        }

        return $lines;
    }

    /**
     * @param list<SecurityFinding>|null $findings Null while being checked
     * @return list<string>
     */
    private function vulnerabilities(string $title, ?array $findings, ?string $error, int $width, ?FindingFilter $filter): array
    {
        $hasFindings = $findings !== null && $findings !== [];

        if ($hasFindings && $filter !== null) {
            $findings = array_values(array_filter($findings, $filter->matches(...)));
        }

        $lines = [$this->heading($title, $findings !== null && $error === null ? count($findings) : null, $width)];

        if ($hasFindings && $findings === []) {
            $lines[] = Line::format($width, ['  No vulnerability matches', self::GRAY]);
        }

        if ($findings === null) {
            $lines[] = Line::format($width, ['  Checking…', self::GRAY]);
        } elseif ($error !== null) {
            array_push($lines, ...$this->paragraph($error, $width, self::RED));
        }

        foreach ($findings ?? [] as $finding) {
            $lines[] = Line::format(
                $width,
                ['  ' . Line::cell($finding->severity, 10), self::RED],
                [$finding->package . ' ' . $finding->version, self::BOLD],
                ['  ' . $finding->id, self::GRAY],
            );
            array_push($lines, ...$this->paragraph($finding->title, $width, '', 12));

            if ($finding->link !== null) {
                array_push($lines, ...$this->paragraph($finding->link, $width, self::GRAY, 12));
            }
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function confirmation(Dashboard $dashboard, int $width): array
    {
        $count = count($dashboard->updatable());
        $lines = [Line::format($width, [$count > 0 ? sprintf('  Update %d project(s)?', $count) : '  Nothing to update', self::BOLD]), ''];

        if ($dashboard->npm) {
            $choice  = fn (bool $on, string $key, string $label) => [sprintf('%s %s %s   ', $on ? '◼' : '◻', $key, $label), $on ? self::CYAN : self::GRAY];
            $lines[] = Line::format(
                $width,
                '  ',
                $choice($dashboard->updateComposer, '1', 'Composer packages'),
                $choice($dashboard->updateNpm, '2', 'npm packages'),
            );
            $lines[] = '';
        }

        foreach ($dashboard->preview as $result) {
            if ($result->reason === UpdateResult::DRY_RUN) {
                $lines[] = Line::format(
                    $width,
                    ['  → ', self::GREEN],
                    $result->project->name,
                    ['  ' . match (true) {
                        $result->packages !== []                                    => implode(', ', $result->packages),
                        in_array($result->project->path, $dashboard->npmOnly, true) => 'npm packages only',
                        default                                                     => 'all packages',
                    }, self::GRAY],
                );
            } else {
                $lines[] = Line::format(
                    $width,
                    ['  ⚠ ', self::YELLOW],
                    $result->project->name,
                    ['  skipped: ' . $this->explain($result->reason), self::GRAY],
                );
            }
        }

        if ($count > 0 && ($dashboard->branch !== null || $dashboard->checks !== [] || $dashboard->npmMode !== null)) {
            $lines[] = '';

            if ($dashboard->branch !== null) {
                $lines[] = Line::format($width, ['  On branch  ', self::GRAY], $dashboard->branch);
            }

            if ($dashboard->npmMode !== null) {
                $lines[] = Line::format($width, ['  Then run   ', self::GRAY], NpmUpdater::command($dashboard->npmMode), ['  where npm is used', self::GRAY]);
            }

            foreach ($dashboard->checks as $check) {
                $lines[] = Line::format($width, ['  Then run   ', self::GRAY], $check);
            }
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function progress(Dashboard $dashboard, int $width): array
    {
        $count = static fn (UpdateStatus $status) => count(array_filter(
            $dashboard->results,
            static fn (UpdateResult $result) => $result->status === $status,
        ));
        $lines = [
            $dashboard->isUpdating
                ? Line::format($width, [sprintf('  Updating: %d of %d finished', count($dashboard->results), $dashboard->total), self::BOLD])
                : Line::format(
                    $width,
                    [sprintf('  ✔ %d updated', $count(UpdateStatus::SUCCESS)), self::GREEN],
                    [sprintf('   ⚠ %d skipped', $count(UpdateStatus::SKIPPED)), self::YELLOW],
                    [sprintf('   ✖ %d failed', $count(UpdateStatus::FAILED)), self::RED],
                ),
            '',
        ];

        // Running updates come first, so that they stay visible when there are many results
        foreach ($dashboard->running as $update) {
            $lines[] = Line::format(
                $width,
                ['  … ', self::CYAN],
                [$update->project->name, self::BOLD],
                sprintf(' %ds', (int) $update->seconds),
                ['  ' . $update->activity, self::GRAY],
            );
        }

        foreach (array_reverse($dashboard->results) as $result) {
            $lines = [...$lines, ...$this->result($result, $width)];
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function result(UpdateResult $result, int $width): array
    {
        $lines = [Line::format(
            $width,
            '  ',
            $this->updateCell($result),
            ['  ' . $result->project->name, self::BOLD],
            ['  ' . ($result->reason !== null ? $this->explain($result->reason) : sprintf('%.1fs', $result->duration)), self::GRAY],
        )];

        $direct   = array_filter($result->changes, static fn (PackageChange $change) => $change->direct);
        $indirect = count($result->changes) - count($direct);

        foreach ($direct as $change) {
            $lines[] = Line::format(
                $width,
                sprintf('      %s %s → ', $change->name, $change->from ?? 'none'),
                [$change->to ?? 'removed', self::GREEN],
            );
        }

        if ($indirect > 0) {
            $lines[] = Line::format($width, [sprintf('      %d indirect package change(s)', $indirect), self::GRAY]);
        } elseif ($direct === [] && $result->status === UpdateStatus::SUCCESS) {
            $lines[] = Line::format($width, ['      no package changes', self::GRAY]);
        }

        return $result->errorDetail() !== ''
            ? [...$lines, ...$this->paragraph($result->errorDetail(), $width, self::RED, 6)]
            : $lines;
    }

    private function explain(?string $reason): string
    {
        return match ($reason) {
            'DIRTY_GIT'       => 'it has uncommitted changes',
            'NOT_GIT_REPO'    => 'it is not in a git repository',
            'BRANCH_EXISTS'   => 'the update branch already exists',
            'NOT_VULNERABLE'  => 'no known vulnerabilities to fix',
            'NO_PACKAGE_LOCK' => 'it has no package-lock.json',
            'NOT_CHECKED'     => 'it has not been checked for vulnerabilities yet',
            'AUDIT_FAILED'    => 'it could not be checked for vulnerabilities',
            default           => (string) $reason,
        };
    }

    private function heading(string $title, ?int $count, int $width): string
    {
        return Line::format($width, ['  ' . $title, self::CYAN], [$count !== null ? sprintf('  %d', $count) : '', self::GRAY]);
    }

    /**
     * @return list<string>
     */
    private function paragraph(string $text, int $width, string $style = '', int $indent = 2): array
    {
        return array_map(
            static fn (string $line) => Line::format($width, [str_repeat(' ', $indent) . $line, $style]),
            Line::wrap(trim($text), $width - $indent - 1),
        );
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private function scrolled(Dashboard $dashboard, array $lines, int $space): array
    {
        $dashboard->scroll = min($dashboard->scroll, max(0, count($lines) - $space));

        return array_slice($lines, $dashboard->scroll, $space);
    }

    private function keys(Dashboard $dashboard, int $width): string
    {
        return match (true) {
            $dashboard->searching              => 'type to search   enter keep   esc clear',
            $dashboard->isUpdating             => '↑↓ scroll   ctrl+c stop',
            $dashboard->view === View::UPDATE  => '↑↓ scroll   enter back to the list',
            $dashboard->view === View::CONFIRM => $dashboard->updatable() !== []
                ? ($dashboard->npm ? 'enter update   1 2 choose   esc cancel   ↑↓ scroll' : 'enter update   esc cancel   ↑↓ scroll')
                : 'enter back to the list',
            $dashboard->view === View::DETAILS => $width < 80
                ? '/ find  f severity  u update  s security fixes  esc back'
                : '/ find  f severity  p package  u update  s security fixes  r reload  esc back',
            $width < 80                        => 'space select  enter open  u update  s security  q quit',
            $width < 92                        => 'space select  / find  f filter  enter open  u update  s security  q quit',
            default                            => 'space select  a all  / find  f filter  enter open  u update  s security  r reload  q quit',
        };
    }
}
