<?php

declare(strict_types=1);

namespace Orchard\Ui;

use Orchard\DTO\Project;
use Orchard\DTO\UpdateResult;
use Orchard\Exception\UpdateStoppedException;
use Orchard\Service\NpmUpdater;
use Orchard\Service\ProjectScanner;
use Orchard\Service\UpdateListener;
use Orchard\Service\UpdateOrchestrator;

/**
 * Connects keys, background checks and updates to the screen until the user quits.
 */
class TerminalUi implements UpdateListener
{
    private const WAIT_SECONDS = 0.05;

    private readonly DashboardView $view;

    public function __construct(
        private readonly Screen $screen,
        private readonly Dashboard $dashboard,
        private readonly BackgroundChecks $checks,
        private readonly UpdateOrchestrator $orchestrator,
        private readonly ProjectScanner $scanner,
        private readonly int $parallel,
        private readonly int $timeout,
    ) {
        $this->view = new DashboardView();
    }

    public function run(): void
    {
        $this->screen->open();

        try {
            foreach ($this->dashboard->rows as $row) {
                $row->checksNpm = $this->checks->add($row->project);
            }

            while (true) {
                $this->draw();

                foreach ($this->screen->readKeys(self::WAIT_SECONDS) as $key) {
                    $action = $this->dashboard->handleKey($key);

                    if ($action === Action::QUIT) {
                        return;
                    }

                    if ($action !== null) {
                        $this->perform($action);
                        // Keys typed ahead were not meant for what is shown now
                        break;
                    }
                }
            }
        } finally {
            $this->checks->stop();
            $this->screen->close();
        }
    }

    public function progress(array $running, int $finished, int $total): void
    {
        $this->dashboard->running = $running;

        foreach ($this->screen->readKeys(0) as $key) {
            if ($this->dashboard->handleKey($key) === Action::STOP_UPDATE) {
                throw new UpdateStoppedException();
            }
        }

        $this->draw();
    }

    public function finished(UpdateResult $result): void
    {
        $this->dashboard->updated($result);
    }

    private function draw(): void
    {
        foreach ($this->checks->poll() as [$project, $result]) {
            $this->dashboard->checked($project, $result);
        }

        $this->dashboard->settle();
        $this->screen->draw($this->view->render($this->dashboard, ...[...$this->screen->size(), $this->checks->remaining()]));
    }

    private function perform(Action $action): void
    {
        match ($action) {
            Action::REFRESH                 => $this->refresh(array_column($this->dashboard->rows, 'project')),
            Action::PREVIEW_UPDATE          => $this->preview(security: false),
            Action::PREVIEW_SECURITY_UPDATE => $this->preview(security: true),
            Action::CHANGE_MANAGERS         => $this->preview($this->dashboard->security),
            Action::START_UPDATE            => $this->update(),
            default                         => null,
        };
    }

    private function preview(bool $security): void
    {
        $projects = [];
        $packages = [];
        $excluded = [];

        $npmOnly  = [];
        $composer = $this->dashboard->updateComposer || !$this->dashboard->npm;
        $npmMode  = match (true) {
            !$this->dashboard->npm || !$this->dashboard->updateNpm => null,
            $security                                              => NpmUpdater::FIX,
            default                                                => NpmUpdater::UPDATE,
        };
        $npm = new NpmUpdater();

        foreach ($this->dashboard->targets() as $row) {
            $hasNpm = $npmMode !== null && $npm->applies($row->project->path);

            if (!$composer) {
                // Only npm runs
                $reason = match (true) {
                    !$hasNpm                   => 'NO_PACKAGE_LOCK',
                    !$security                 => null,
                    $row->npm === null         => 'NOT_CHECKED',
                    $row->npm->error !== null  => 'AUDIT_FAILED',
                    $row->npm->findings === [] => 'NOT_VULNERABLE',
                    default                    => null,
                };

                if ($reason === null) {
                    $npmOnly[] = $row->project->path;
                }
            } else {
                $reason = match (true) {
                    !$security                         => null,
                    $row->audit === null               => 'NOT_CHECKED',
                    $row->audit->error !== null        => 'AUDIT_FAILED',
                    $row->vulnerablePackages() === []  => 'NOT_VULNERABLE',
                    default                            => null,
                };

                // Composer has nothing to fix, but npm has
                if ($reason === 'NOT_VULNERABLE' && $hasNpm && ($row->npm?->findings ?? []) !== []) {
                    $reason    = null;
                    $npmOnly[] = $row->project->path;
                }
            }

            if ($reason !== null) {
                $excluded[] = UpdateResult::skipped($row->project, $reason);
                continue;
            }

            $projects[] = $row->project;

            if ($security && $composer && $row->vulnerablePackages() !== []) {
                $packages[$row->project->path] = $row->vulnerablePackages();
            }
        }

        $this->dashboard->npmMode  = $npmMode;
        $this->dashboard->npmOnly  = $npmOnly;
        $this->dashboard->security = $security;
        $this->dashboard->confirm([
            ...$this->orchestrator->run(
                $projects,
                dryRun: true,
                autoBranchName: $this->dashboard->branch,
                packages: $packages,
                npm: $npmMode,
                npmOnly: $npmOnly,
            ),
            ...$excluded,
        ]);
    }

    private function update(): void
    {
        $updates  = $this->dashboard->updatable();
        $projects = array_column($updates, 'project');
        $message  = null;

        // Composer must not read a project while another Composer changes it
        array_walk($projects, fn (Project $project) => $this->checks->cancel($project));

        $this->dashboard->updateStarted(count($projects));

        try {
            $this->orchestrator->run(
                $projects,
                parallel: $this->parallel,
                autoBranchName: $this->dashboard->branch,
                timeout: $this->timeout,
                listener: $this,
                packages: array_filter(array_combine(
                    array_column($projects, 'path'),
                    array_column($updates, 'packages'),
                )),
                checks: $this->dashboard->checks,
                npm: $this->dashboard->npmMode,
                npmOnly: $this->dashboard->npmOnly,
                onlyFixable: $this->dashboard->security,
            );
        } catch (UpdateStoppedException) {
            $names   = array_column(array_column($this->dashboard->running, 'project'), 'name');
            $message = 'Stopped.' . ($names !== [] ? ' Look for unfinished changes in ' . implode(', ', $names) . '.' : '');
        }

        $this->dashboard->updateEnded($message);
        $this->refresh($projects);
    }

    /**
     * @param list<Project> $projects
     */
    private function refresh(array $projects): void
    {
        foreach ($projects as $project) {
            $row = $this->dashboard->row($project);

            if ($row !== null) {
                $row->project  = $this->scanner->inspect($project->path, $project->name);
                $row->audit     = null;
                $row->npm       = null;
                $row->outdated  = null;
                $row->checksNpm = $this->checks->add($row->project);
            }
        }
    }
}
