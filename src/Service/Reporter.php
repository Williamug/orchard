<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\AuditResult;
use Orchard\DTO\NpmAuditResult;
use Orchard\DTO\OutdatedResult;
use Orchard\DTO\PackageChange;
use Orchard\DTO\Project;
use Orchard\DTO\SecurityFinding;
use Orchard\DTO\StatusResult;
use Orchard\DTO\SupportState;
use Orchard\DTO\SupportStatus;
use Orchard\DTO\UpdateResult;
use Orchard\DTO\UpdateStatus;
use Orchard\Ui\Logo;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Terminal;

class Reporter
{
    // Icons
    private const ICON_SUCCESS = '✔';
    private const ICON_SKIPPED = '⚠';
    /** Shown by every command that finds no project */
    public const NOTHING_FOUND = '<comment>No Laravel projects found. Go to the folder with your projects and run "orchard park".</comment>';

    private const ICON_FAILED  = '✖';

    private const MAX_ERROR_LINES = 20;
    private const MAX_OTHER_FILES = 5;
    private const MAX_FINDINGS    = 5;

    /** Whether the audit output ends with an empty line */
    private bool $auditGap = true;

    // -------------------------------------------------------------------------
    // Error reporting
    // -------------------------------------------------------------------------

    public function renderErrorHuman(OutputInterface $output, string $message): void
    {
        $output->writeln(sprintf('<error>%s</error>', OutputFormatter::escape($message)));
    }

    public function renderErrorJson(OutputInterface $output, string $message): void
    {
        $output->writeln(json_encode(
            ['error' => $message],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        ));
    }

    // -------------------------------------------------------------------------
    // Update reporting
    // -------------------------------------------------------------------------

    /**
     * @param list<UpdateResult> $preview Results of a dry run
     * @param array<string, array{base: string, default: string|null}> $targets Where pull requests go, by project path
     */
    public function renderUpdatePreview(OutputInterface $output, array $preview, ?string $branch, array $targets = []): void
    {
        $output->writeln('');

        foreach ($preview as $result) {
            if ($result->reason !== UpdateResult::DRY_RUN) {
                $output->writeln(sprintf(
                    '  <comment>%s</comment> <options=bold>%s</> will be skipped (%s)',
                    self::ICON_SKIPPED,
                    $result->project->name,
                    $result->reason,
                ));
                $this->renderErrorDetail($output, $result->errorDetail());
                continue;
            }

            $output->writeln(sprintf('  <info>→</info> <options=bold>%s</> will be updated', $result->project->name));
            $this->renderTargets($output, $result);

            if (isset($targets[$result->project->path])) {
                $output->writeln('      ' . $this->describeTarget($targets[$result->project->path]));
            }
        }

        if ($branch !== null) {
            $output->writeln(sprintf('    <comment>on branch %s</comment>', $branch));
        }

        $output->writeln('');
    }

    public function renderUpdateResult(OutputInterface $output, UpdateResult $result): void
    {
        $icon = match ($result->status) {
            UpdateStatus::SUCCESS => sprintf('<info>%s</info>', self::ICON_SUCCESS),
            UpdateStatus::SKIPPED => sprintf('<comment>%s</comment>', self::ICON_SKIPPED),
            UpdateStatus::FAILED  => sprintf('<error>%s</error>', self::ICON_FAILED),
        };

        $detail = $result->reason
            ? sprintf(' (%s)', $result->reason)
            : sprintf(' [%.1fs]', $result->duration);

        $output->writeln(sprintf('  %s <options=bold>%s</> — %s%s', $icon, $result->project->name, $result->status->value, $detail));

        if ($result->branch !== null) {
            $output->writeln(sprintf('      <comment>on branch %s</comment>', $result->branch));
        }

        if ($result->reason === UpdateResult::DRY_RUN) {
            $this->renderTargets($output, $result);
        }

        $this->renderPackageChanges($output, $result);
        $this->renderErrorDetail($output, $result->errorDetail());
    }

    /**
     * Show what it brought to install vulnerable versions, because there were no others.
     */
    public function renderVulnerabilities(OutputInterface $output, UpdateResult $result): void
    {
        ['before' => $before, 'after' => $after] = $result->vulnerabilities ?? ['before' => null, 'after' => 0];

        $output->writeln(sprintf(
            '  <info>%s</info> <options=bold>%s</> — %s',
            self::ICON_SUCCESS,
            $result->project->name,
            ($before !== null ? sprintf('%d known vulnerabilities before, <info>%d now</info>', $before, $after) : sprintf('%d known vulnerabilities now', $after))
                . ($after > 0 ? '. The rest need newer major versions in composer.json.' : '.'),
        ));
    }

    /**
     * Show what happened to a result after the update itself.
     */
    public function renderPublished(OutputInterface $output, UpdateResult $result, string $outcome): void
    {
        $output->writeln(sprintf(
            '  <info>%s</info> <options=bold>%s</> — %s',
            self::ICON_SUCCESS,
            $result->project->name,
            OutputFormatter::escape($outcome),
        ));
    }

    /**
     * Name committed files that a dependency update would not be expected to change.
     */
    public function renderOtherFiles(OutputInterface $output, UpdateResult $result): void
    {
        $files  = $output->isVerbose() ? $result->otherFiles : array_slice($result->otherFiles, 0, self::MAX_OTHER_FILES);
        $hidden = count($result->otherFiles) - count($files);

        if ($files !== []) {
            $output->writeln(sprintf(
                '      <comment>also changed while Composer ran: %s%s</comment>',
                OutputFormatter::escape(implode(', ', $files)),
                $hidden > 0 ? sprintf(' and %d more, use -v to list them', $hidden) : '',
            ));
        }
    }

    /**
     * Point out pull requests that don't go into the default branch, which is easy to miss.
     *
     * @param list<Project> $projects
     * @param array<string, array{base: string, default: string|null}> $targets By project path
     */
    public function renderUnusualTargets(OutputInterface $output, array $projects, array $targets): void
    {
        foreach ($projects as $project) {
            $target = $targets[$project->path] ?? null;

            if ($target !== null && $this->isUnusual($target)) {
                $output->writeln(sprintf(
                    '  <comment>%s</comment> <options=bold>%s</> — %s',
                    self::ICON_SKIPPED,
                    $project->name,
                    $this->describeTarget($target),
                ));
            }
        }
    }

    /**
     * @param array{base: string, default: string|null} $target
     */
    private function isUnusual(array $target): bool
    {
        return $target['default'] !== null && $target['default'] !== $target['base'];
    }

    /**
     * @param array{base: string, default: string|null} $target
     */
    private function describeTarget(array $target): string
    {
        return $this->isUnusual($target)
            ? sprintf('<comment>pull request into %s, not the default branch %s</comment>', $target['base'], $target['default'])
            : sprintf('<fg=gray>pull request into %s</>', $target['base']);
    }

    public function renderUpdateWarning(OutputInterface $output, UpdateResult $result): void
    {
        $output->writeln(sprintf(
            '  <comment>%s</comment> <options=bold>%s</> — %s',
            self::ICON_SKIPPED,
            $result->project->name,
            str_replace("\n", "\n      ", OutputFormatter::escape((string) $result->warning)),
        ));
    }

    /**
     * @param list<UpdateResult> $results
     */
    public function renderUpdateSummary(OutputInterface $output, array $results, float $totalTime): void
    {
        $counts = $this->countResults($results);

        $minutes = intdiv((int) $totalTime, 60);
        $seconds = (int) $totalTime % 60;
        $timeStr = $minutes > 0
            ? sprintf('%dm %ds', $minutes, $seconds)
            : sprintf('%ds', $seconds);

        $output->writeln('');
        $output->writeln('<options=bold>' . Logo::NAME . ' Summary</>');
        $output->writeln(str_repeat('-', 19));
        $output->writeln(sprintf('<info>%s %d updated</info>', self::ICON_SUCCESS, $counts['success']));
        $output->writeln(sprintf('<comment>%s %d skipped</comment>', self::ICON_SKIPPED, $counts['skipped']));
        $output->writeln(sprintf('<error>%s %d failed</error>', self::ICON_FAILED, $counts['failed']));
        $output->writeln(sprintf('Total time: %s', $timeStr));
        $output->writeln('');
    }

    /**
     * @param list<UpdateResult> $results
     * @param list<string>       $checks
     */
    public function renderUpdateJson(OutputInterface $output, array $results, float $totalTime, array $checks = []): void
    {
        $counts = $this->countResults($results);

        $payload = [
            'summary' => [
                'updated'    => $counts['success'],
                'skipped'    => $counts['skipped'],
                'failed'     => $counts['failed'],
                'total_time' => round($totalTime, 2),
            ],
            // What must succeed after each update, so that a dry run can say so
            'checks'   => $checks,
            'projects' => array_map(fn (UpdateResult $r) => [
                'name'         => $r->project->name,
                'path'         => $r->project->path,
                'status'       => $r->status->value,
                'reason'       => $r->reason,
                'duration'     => round($r->duration, 2),
                'branch'       => $r->branch,
                'packages'     => $r->packages,
                'warning'      => $r->warning,
                // Composer installs no version of these, because all that composer.json allows are vulnerable
                'blocked'         => $r->blocked,
                'vulnerabilities' => $r->vulnerabilities,
                'commit'       => $r->commit,
                'pull_request' => $r->pullRequest,
                'base'         => $r->base,
                'other_files'  => $r->otherFiles,
                'upgrade'      => $r->upgrade !== null ? array_diff_key($r->upgrade, ['checks' => 0]) : null,
                'changes'      => array_map(static fn (PackageChange $c) => [
                    'name'    => $c->name,
                    'from'    => $c->from,
                    'to'      => $c->to,
                    'direct'  => $c->direct,
                    'manager' => $c->manager,
                ], $r->changes),
                'error'        => $r->errorDetail() !== '' ? $r->errorDetail() : null,
            ], $results),
        ];

        // Captured process output is not guaranteed to be valid UTF-8
        $output->writeln(json_encode(
            $payload,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        ));
    }

    // -------------------------------------------------------------------------
    // Status reporting
    // -------------------------------------------------------------------------

    /**
     * @param list<StatusResult> $results
     */
    public function renderStatusHuman(OutputInterface $output, array $results): void
    {
        if (empty($results)) {
            $output->writeln(self::NOTHING_FOUND);
            return;
        }

        $table = new Table($output);
        $table->setHeaders(['Project', 'Laravel', 'PHP', 'Git', 'Packages updated', 'Composer', 'Path']);

        foreach ($results as $result) {
            $p = $result->project;

            $git = match (true) {
                !$p->isGitRepo  => '<comment>no repo</comment>',
                $p->isGitClean  => '<info>clean</info>',
                default         => sprintf('<error>dirty</error>%s', $p->uncommittedFiles !== null ? sprintf(' (%d)', count($p->uncommittedFiles)) : ''),
            };

            $table->addRow([
                $p->name,
                $this->supported($p->laravelVersion, $p->laravelSupport),
                $this->supported($p->phpConstraint, $p->phpSupport),
                $git,
                RelativeTime::since($p->packagesUpdated) ?? '<fg=gray>–</>',
                $result->composerVersion ?? '<comment>unknown</comment>',
                $p->path,
            ]);
        }

        $table->render();
        $this->renderSupportWarnings($output, array_map(static fn (StatusResult $result) => $result->project, $results));
        $this->renderPendingUpdates($output, array_map(static fn (StatusResult $result) => $result->project, $results));
    }

    /**
     * @return array<string, mixed>
     */
    private function activityJson(Project $project): array
    {
        return [
            'last_commit'       => $project->lastCommit,
            'packages_updated'  => $project->packagesUpdated,
            'uncommitted_files' => $project->uncommittedFiles,
            'pending_updates'   => $project->pendingUpdates,
        ];
    }

    /**
     * Updates that wait in a branch or pull request, because status shows the state without them.
     *
     * @param list<Project> $projects
     */
    private function renderPendingUpdates(OutputInterface $output, array $projects): void
    {
        $pending = array_filter($projects, static fn (Project $project) => $project->pendingUpdates !== []);

        if ($pending === []) {
            return;
        }

        $output->writeln('');
        $output->writeln('<info>Updates waiting to be merged</info>');

        $width = max(array_map(static fn (Project $project) => mb_strlen($project->name), $pending));

        foreach ($pending as $project) {
            $update = $project->pendingUpdates[0];
            $output->writeln(sprintf('  ↗ %s  %s', str_pad($project->name, $width + max(0, strlen($project->name) - mb_strlen($project->name))), $update['pull_request'] ?? 'branch ' . $update['branch']));
        }

        $output->writeln('<fg=gray>  The table shows these projects without their update. Merge it and pull to see the result.</>');
    }

    /**
     * A version, coloured by whether it still gets security fixes.
     */
    private function supported(?string $version, ?SupportStatus $support): string
    {
        if ($version === null) {
            return '<comment>unknown</comment>';
        }

        $colour = match (true) {
            $support === null                                                  => null,
            $support->state === SupportState::ENDED                            => 'red',
            $support->endsSoon || $support->state === SupportState::SECURITY => 'yellow',
            default                                                            => null,
        };

        return $colour !== null
            ? sprintf('<fg=%s>%s</>', $colour, OutputFormatter::escape($version))
            : OutputFormatter::escape($version);
    }

    /**
     * Lists the Laravel and PHP versions that get no security fixes, or will not soon.
     *
     * @param list<Project> $projects
     */
    private function renderSupportWarnings(OutputInterface $output, array $projects): void
    {
        $warnings = [];

        foreach ($projects as $project) {
            foreach ($project->supportWarnings() as $support) {
                $warnings[] = [$project->name, $support];
            }
        }

        if ($warnings === []) {
            return;
        }

        $nameWidth = max(array_map(static fn (array $warning) => mb_strwidth($warning[0]), $warnings));
        $previous  = null;
        $isLowest  = false;

        $output->writeln('');
        $output->writeln('<options=bold>Laravel and PHP versions without security fixes, now or within 90 days</>');

        foreach ($warnings as [$name, $support]) {
            // Each project is named once
            $shown     = $name === $previous ? '' : $name;
            $previous  = $name;
            $isLowest  = $isLowest || $support->basis === SupportPolicy::LOWEST;

            $output->writeln(sprintf(
                '  %s %s  %s  <fg=gray>%s</>',
                $support->state === SupportState::ENDED ? '<fg=red>✖</>' : '<fg=yellow>⚠</>',
                OutputFormatter::escape($shown . str_repeat(' ', $nameWidth - mb_strwidth($shown))),
                str_pad($support->product . ' ' . $support->version, 11),
                OutputFormatter::escape($support->describe()),
            ));
        }

        if ($isLowest) {
            // It may not be what the servers run
            $output->writeln('');
            $output->writeln('<fg=gray>PHP versions are the lowest that composer.json allows, unless it sets config.platform.php.</>');
        }
    }

    /**
     * @param list<StatusResult> $results
     */
    public function renderStatusJson(OutputInterface $output, array $results): void
    {
        $payload = array_map(fn (StatusResult $r) => [
            'name'            => $r->project->name,
            'path'            => $r->project->path,
            'laravel_version' => $r->project->laravelVersion,
            'php_constraint'  => $r->project->phpConstraint,
            'laravel_support' => $r->project->laravelSupport?->toArray(),
            'php_support'     => $r->project->phpSupport?->toArray(),
            'git_status'      => $r->project->gitStatus(),
            ...$this->activityJson($r->project),
            'composer'        => $r->composerVersion,
        ], $results);

        $output->writeln(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    // -------------------------------------------------------------------------
    // Scan reporting
    // -------------------------------------------------------------------------

    /**
     * @param list<Project> $projects
     */
    public function renderScanHuman(OutputInterface $output, array $projects): void
    {
        if (empty($projects)) {
            $output->writeln(self::NOTHING_FOUND);
            return;
        }

        $output->writeln(sprintf('<info>Found %d Laravel project(s):</info>', count($projects)));
        $output->writeln('');

        foreach ($projects as $project) {
            $git = match (true) {
                !$project->isGitRepo => '<comment>[no git]</comment> ',
                !$project->isGitClean => '<error>[dirty]</error> ',
                default => '',
            };

            $output->writeln(sprintf(
                '  • <options=bold>%s</> %s<fg=gray>%s</>',
                $project->name,
                $git,
                $project->path,
            ));
        }

        $output->writeln('');
    }

    /**
     * @param list<Project> $projects
     */
    public function renderScanJson(OutputInterface $output, array $projects): void
    {
        $payload = array_map(fn (Project $p) => [
            'name'            => $p->name,
            'path'            => $p->path,
            'laravel_version' => $p->laravelVersion,
            'php_constraint'  => $p->phpConstraint,
            'git_status'      => $p->gitStatus(),
            ...$this->activityJson($p),
        ], $projects);

        $output->writeln(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    // -------------------------------------------------------------------------
    // Outdated reporting
    // -------------------------------------------------------------------------

    /**
     * @param list<OutdatedResult> $results
     */
    public function renderOutdatedHuman(OutputInterface $output, array $results): void
    {
        if (empty($results)) {
            $output->writeln(self::NOTHING_FOUND);
            return;
        }

        foreach ($results as $result) {
            $output->writeln(sprintf('<info>Project: %s</info>', $result->projectName));

            if ($result->failed) {
                $output->writeln(sprintf('  <error>Error: %s</error>', $result->errorOutput));
                $output->writeln('');
                continue;
            }

            if (!$result->hasOutdated()) {
                $output->writeln('  <comment>Up to date.</comment>');
                $output->writeln('');
                continue;
            }

            $table = new Table($output);
            $table->setHeaders(['Package', 'Current', 'Latest', 'Status']);

            foreach ($result->packages as $pkg) {
                $table->addRow([
                    $pkg['name'] ?? '',
                    $pkg['version'] ?? '',
                    $pkg['latest'] ?? '',
                    $pkg['latest-status'] ?? '',
                ]);
            }

            $table->render();
            $output->writeln('');
        }
    }

    /**
     * @param list<OutdatedResult> $results
     */
    public function renderOutdatedJson(OutputInterface $output, array $results): void
    {
        $payload = array_map(fn (OutdatedResult $r) => [
            'project'  => $r->projectName,
            'path'     => $r->projectPath,
            'failed'   => $r->failed,
            'error'    => $r->errorOutput,
            'packages' => $r->packages,
        ], $results);

        $output->writeln(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    // -------------------------------------------------------------------------
    // Audit reporting
    // -------------------------------------------------------------------------

    public function renderAuditResult(OutputInterface $output, AuditResult $result, ?NpmAuditResult $npm = null): void
    {
        $name     = sprintf('<options=bold>%s</>', OutputFormatter::escape($result->project->name));
        $problems = count($result->findings) + count($npm->findings ?? []);
        $failed   = $result->error !== null || $npm?->error !== null;

        if ($problems === 0 && !$failed) {
            $this->auditGap = false;
            $output->writeln(sprintf('<info>%s</info> %s  <fg=gray>no known vulnerabilities</>', self::ICON_SUCCESS, $name));

            if ($npm !== null && !$npm->checked()) {
                $output->writeln(sprintf('  <fg=gray>npm %s</>', OutputFormatter::escape((string) $npm->notChecked)));
            }

            $this->renderAbandoned($output, $result);

            return;
        }

        // Projects with details are set apart. Projects without them form a compact list.
        if (!$this->auditGap) {
            $output->writeln('');
        }

        $this->auditGap = true;

        $output->writeln($problems > 0
            ? sprintf('<fg=red>%s</> %s  <fg=gray>%d known problem%s</>', self::ICON_FAILED, $name, $problems, $problems === 1 ? '' : 's')
            : sprintf('<fg=yellow>%s</> %s  <fg=gray>could not be checked completely</>', self::ICON_SKIPPED, $name));

        $this->renderAuditPart($output, 'Composer', $result->findings, $result->error);
        $this->renderAbandoned($output, $result);

        if ($npm !== null) {
            $npm->checked()
                ? $this->renderAuditPart($output, 'npm', $npm->findings, $npm->error)
                : $this->renderAuditLine($output, 'npm', sprintf('<fg=gray>%s</>', OutputFormatter::escape((string) $npm->notChecked)));
        }

        $output->writeln('');
    }

    /**
     * @param list<SecurityFinding> $findings
     */
    private function renderAuditPart(OutputInterface $output, string $label, array $findings, ?string $error): void
    {
        if ($error !== null) {
            $this->renderAuditLine($output, $label, '<comment>could not be checked</comment>');
            $this->renderErrorDetail($output, $error);

            return;
        }

        if ($findings === []) {
            $this->renderAuditLine($output, $label, '<info>no known vulnerabilities</info>');

            return;
        }

        $counts = array_count_values(array_column($findings, 'severity'));
        $parts  = [sprintf('%d problem%s', count($findings), count($findings) === 1 ? '' : 's')];

        foreach ($counts as $severity => $count) {
            $parts[] = sprintf('%d %s', $count, $this->severityWord((string) $severity));
        }

        $this->renderAuditLine($output, $label, implode(' <fg=gray>·</> ', $parts));
        $this->renderFindings($output, $findings);
    }

    private function renderAuditLine(OutputInterface $output, string $label, string $text): void
    {
        $output->writeln('');
        $output->writeln(sprintf('  <options=bold>%s</>%s%s', $label, str_repeat(' ', max(1, 11 - strlen($label))), $text));
    }

    private function renderAbandoned(OutputInterface $output, AuditResult $result): void
    {
        foreach ($result->abandoned as $package => $replacement) {
            $output->writeln(sprintf(
                '    <comment>%s is abandoned%s</comment>',
                OutputFormatter::escape($package),
                $replacement !== null ? sprintf(', use %s instead', OutputFormatter::escape($replacement)) : '',
            ));
        }
    }

    /**
     * @param list<AuditResult>          $results
     * @param array<int, NpmAuditResult> $npm By the index of the project in $results
     */
    public function renderAuditSummary(OutputInterface $output, array $results, array $npm = []): void
    {
        $passed = $vulnerable = $notChecked = 0;
        $severities = [];

        foreach ($results as $index => $result) {
            $other = $npm[$index] ?? null;

            foreach ([...$result->findings, ...$other->findings ?? []] as $finding) {
                $severities[$finding->severity] = ($severities[$finding->severity] ?? 0) + 1;
            }

            if ($result->findings !== [] || ($other !== null && $other->findings !== [])) {
                $vulnerable++;
            } elseif ($result->passed() && ($other === null || $other->passed())) {
                $passed++;
            }

            if ($other !== null && !$other->checked()) {
                $notChecked++;
            }
        }

        $output->writeln('');
        $output->writeln('<options=bold>' . Logo::NAME . ' Summary</>');
        $output->writeln(str_repeat('-', 19));
        $output->writeln(sprintf('<info>%s %d without known vulnerabilities</info>', self::ICON_SUCCESS, $passed));
        $output->writeln(sprintf('<fg=red>%s %d vulnerable</>', self::ICON_FAILED, $vulnerable));
        $output->writeln(sprintf('<fg=yellow>%s %d could not be checked</>', self::ICON_SKIPPED, count($results) - $passed - $vulnerable));

        if ($severities !== []) {
            uksort($severities, fn (string $a, string $b) => $this->severityRank($a) <=> $this->severityRank($b));
            $output->writeln(sprintf(
                '  %s problems: %s',
                number_format(array_sum($severities)),
                implode(' <fg=gray>·</> ', array_map(
                    fn (string $severity, int $count) => number_format($count) . ' ' . $this->severityWord($severity),
                    array_keys($severities),
                    $severities,
                )),
            ));
        }

        if ($notChecked > 0) {
            $output->writeln(sprintf('<fg=gray>%d project(s) with JavaScript packages that npm could not read</>', $notChecked));
        }

        $output->writeln('');
    }

    public function renderAuditJson(OutputInterface $output, array $results, ?array $npm = null): void
    {
        $payload = array_map(fn (AuditResult $r, int $index) => [
            'project'         => $r->project->name,
            'path'            => $r->project->path,
            'failed'          => $r->error !== null,
            'error'           => $r->error,
            'vulnerabilities' => $this->findingsJson($r->findings),
            'abandoned'       => array_map(
                static fn (string $package, ?string $replacement) => ['package' => $package, 'replacement' => $replacement],
                array_keys($r->abandoned),
                $r->abandoned,
            ),
            // Null if npm was not used, because it was turned off or is not installed
            'npm'             => $npm === null ? null : $this->npmJson($npm[$index] ?? null),
        ], $results, array_keys($results));

        $output->writeln(json_encode(
            $payload,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        ));
    }

    /**
     * @param list<SecurityFinding> $findings
     * @return list<array<string, string|null>>
     */
    private function findingsJson(array $findings): array
    {
        return array_map(static fn (SecurityFinding $f) => [
            'package'           => $f->package,
            'version'           => $f->version,
            'severity'          => $f->severity,
            'title'             => $f->title,
            'id'                => $f->id,
            'affected_versions' => $f->affectedVersions,
            'link'              => $f->link,
        ], $findings);
    }

    /**
     * @return array<string, mixed>|null Null for projects without JavaScript packages
     */
    private function npmJson(?NpmAuditResult $result): ?array
    {
        return $result === null ? null : [
            'checked'         => $result->checked(),
            'reason'          => $result->notChecked,
            'failed'          => $result->error !== null,
            'error'           => $result->error,
            'vulnerabilities' => $this->findingsJson($result->findings),
        ];
    }


    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Findings grouped by package, each with its severity and what is wrong.
     *
     * @param list<SecurityFinding> $findings Most severe first
     */
    private function renderFindings(OutputInterface $output, array $findings): void
    {
        $verbose  = $output->isVerbose();
        $visible  = $verbose ? $findings : array_slice($findings, 0, self::MAX_FINDINGS);
        $indent   = str_repeat(' ', 16);
        $width    = max(40, (new Terminal())->getWidth() - strlen($indent));
        $packages = [];

        foreach ($visible as $finding) {
            $packages[trim($finding->package . ' ' . ($finding->version ?? ''))][] = $finding;
        }

        foreach ($packages as $package => $group) {
            $output->writeln(sprintf('    <options=bold>%s</>', OutputFormatter::escape($package)));

            foreach ($group as $finding) {
                // npm starts titles with the package name, which is already shown
                $title = preg_replace('~^' . preg_quote($finding->package, '~') . ':\s*~i', '', $finding->title) ?? $finding->title;
                $title = $verbose ? $title : mb_strimwidth($title, 0, $width, '…');

                $output->writeln(sprintf(
                    '      %s%s%s',
                    $this->severityLabel($finding->severity),
                    str_repeat(' ', max(1, 10 - mb_strlen($finding->severity))),
                    OutputFormatter::escape($title),
                ));

                if ($verbose) {
                    $details = array_filter([
                        $finding->id,
                        $finding->affectedVersions !== null ? 'affects ' . $finding->affectedVersions : null,
                        $finding->link,
                    ]);
                    $output->writeln(sprintf('%s<fg=gray>%s</>', $indent, OutputFormatter::escape(implode(' · ', $details))));
                }
            }
        }

        if (count($findings) > count($visible)) {
            $output->writeln(sprintf(
                '    <fg=gray>+ %d more, equally or less severe · use -v to list them all</>',
                count($findings) - count($visible),
            ));
        }
    }

    /**
     * Blocklists such as malware first, then by severity.
     */
    private function severityRank(string $severity): int
    {
        $rank = array_search($severity, ['critical', 'high', 'medium', 'low', 'unknown'], true);

        return $rank === false ? -1 : $rank;
    }

    /**
     * The severity in its colour, for running text.
     */
    private function severityWord(string $severity): string
    {
        $text = OutputFormatter::escape($severity);

        return match ($severity) {
            'critical', 'high' => "<fg=red>$text</>",
            'medium'           => "<fg=yellow>$text</>",
            'low', 'unknown'   => "<fg=gray>$text</>",
            default            => "<fg=magenta>$text</>",
        };
    }

    /**
     * Readable without colours too, because the word is always there.
     */
    private function severityLabel(string $severity): string
    {
        $text = OutputFormatter::escape(strtoupper($severity));

        return match ($severity) {
            'critical' => "<fg=white;bg=red;options=bold>$text</>",
            'high'     => "<fg=red;options=bold>$text</>",
            'medium'   => "<fg=yellow>$text</>",
            'low', 'unknown' => "<fg=gray>$text</>",
            // A blocklist, such as malware
            default    => "<fg=white;bg=magenta;options=bold>$text</>",
        };
    }

    private function renderTargets(OutputInterface $output, UpdateResult $result): void
    {
        if ($result->packages !== []) {
            $output->writeln(sprintf('      <fg=gray>%s</>', implode(', ', $result->packages)));
        }
    }

    private function renderPackageChanges(OutputInterface $output, UpdateResult $result): void
    {
        if ($result->changes === [] && $result->status === UpdateStatus::SUCCESS) {
            $output->writeln('      <fg=gray>no package changes</>');
            return;
        }

        $indirect = 0;

        foreach ($result->changes as $change) {
            if (!$change->direct && !$output->isVerbose()) {
                $indirect++;
                continue;
            }

            // npm package names can look like Composer's, such as @vue/compiler-sfc
            $name = $change->manager === PackageChange::NPM ? $change->name . ' <fg=gray>(npm)</>' : $change->name;

            $output->writeln('      ' . match (null) {
                $change->from => sprintf('%s <info>%s</info> (added)', $name, $change->to),
                $change->to   => sprintf('%s <comment>%s</comment> (removed)', $name, $change->from),
                default       => sprintf('%s %s → <info>%s</info>', $name, $change->from, $change->to),
            });
        }

        if ($indirect > 0) {
            $output->writeln(sprintf('      <fg=gray>%d indirect package change(s), use -v to list them</>', $indirect));
        }
    }

    private function renderErrorDetail(OutputInterface $output, string $error): void
    {
        if ($error === '') {
            return;
        }

        $lines  = preg_split('/\R/', $error) ?: [];
        $hidden = count($lines) - self::MAX_ERROR_LINES;

        if ($hidden > 0) {
            $output->writeln(sprintf('      <comment>… %d earlier line(s) hidden, use --json for the full output</comment>', $hidden));
            $lines = array_slice($lines, -self::MAX_ERROR_LINES);
        }

        foreach ($lines as $line) {
            $output->writeln('      ' . OutputFormatter::escape($line));
        }
    }

    /**
     * @param list<UpdateResult> $results
     * @return array{success: int, skipped: int, failed: int}
     */
    private function countResults(array $results): array
    {
        $counts = ['success' => 0, 'skipped' => 0, 'failed' => 0];

        foreach ($results as $result) {
            match ($result->status) {
                UpdateStatus::SUCCESS => $counts['success']++,
                UpdateStatus::SKIPPED => $counts['skipped']++,
                UpdateStatus::FAILED  => $counts['failed']++,
            };
        }

        return $counts;
    }
}
