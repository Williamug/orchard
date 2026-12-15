<?php

declare(strict_types=1);

namespace Orchard\Ui;

use Orchard\DTO\AuditResult;
use Orchard\DTO\NpmAuditResult;
use Orchard\DTO\OutdatedResult;
use Orchard\DTO\Project;
use Orchard\DTO\RunningUpdate;
use Orchard\DTO\UpdateResult;
use Orchard\DTO\UpdateStatus;

/**
 * State of the screen, and how keys change it.
 */
final class Dashboard
{
    private const PAGE = 10;

    public View $view       = View::LIST;
    public int $cursor      = 0;
    public int $scroll      = 0;
    public string $search   = '';
    public bool $searching  = false;
    public ?string $message = null;

    /** @var list<ProjectRow> */
    public array $rows;

    /** @var list<UpdateResult> What an update would do, waiting for confirmation */
    public array $preview = [];

    /** How npm updates the previewed projects: NpmUpdater::FIX, NpmUpdater::UPDATE, or null if it does not */
    public ?string $npmMode = null;

    /** Whether the preview only fixes known vulnerabilities */
    public bool $security = false;

    /** What the preview updates. Both start on, and at least one stays on. */
    public bool $updateComposer = true;
    public bool $updateNpm      = true;

    /** @var list<string> Paths of previewed projects where only npm has something to fix */
    public array $npmOnly = [];

    /** @var list<UpdateResult> */
    public array $results = [];

    /** @var list<RunningUpdate> */
    public array $running = [];

    public int $total         = 0;
    public bool $isUpdating   = false;
    private bool $stopPressed = false;

    /**
     * @param list<Project> $projects
     * @param list<string>  $checks Commands that run after each update
     * @param bool          $npm    Whether npm can update packages, so that it can be chosen
     */
    public function __construct(
        array $projects,
        public readonly ?string $branch = null,
        public readonly array $checks = [],
        public readonly bool $npm = false,
    ) {
        $this->rows = array_map(static fn (Project $project) => new ProjectRow($project), $projects);
    }

    /**
     * @return list<ProjectRow> Rows that match the search
     */
    public function visibleRows(): array
    {
        return array_values(array_filter(
            $this->rows,
            fn (ProjectRow $row) => $this->search === '' || mb_stripos($row->project->name, $this->search) !== false,
        ));
    }

    public function current(): ?ProjectRow
    {
        return $this->visibleRows()[$this->cursor] ?? null;
    }

    /**
     * The projects an update applies to: the open one, the selected ones, or else the highlighted one.
     *
     * @return list<ProjectRow>
     */
    public function targets(): array
    {
        $selected = array_values(array_filter($this->rows, static fn (ProjectRow $row) => $row->selected));

        return $this->view === View::DETAILS || $selected === []
            ? array_values(array_filter([$this->current()]))
            : $selected;
    }

    public function row(Project $project): ?ProjectRow
    {
        foreach ($this->rows as $row) {
            if ($row->project->path === $project->path) {
                return $row;
            }
        }

        return null;
    }

    public function checked(Project $project, AuditResult|OutdatedResult|NpmAuditResult $result): void
    {
        $row = $this->row($project);

        if ($row === null) {
            return;
        }

        match (true) {
            $result instanceof AuditResult    => $row->audit = $result,
            $result instanceof NpmAuditResult => $row->npm = $result,
            default                           => $row->outdated = $result,
        };
    }

    /**
     * @param list<UpdateResult> $preview
     */
    public function confirm(array $preview): void
    {
        $this->preview = $preview;
        $this->open(View::CONFIRM);
    }

    /**
     * @return list<UpdateResult> The confirmed updates
     */
    public function updatable(): array
    {
        return array_values(array_filter(
            $this->preview,
            static fn (UpdateResult $result) => $result->reason === UpdateResult::DRY_RUN,
        ));
    }

    public function updateStarted(int $total): void
    {
        $this->total       = $total;
        $this->results     = [];
        $this->running     = [];
        $this->isUpdating  = true;
        $this->stopPressed = false;
        $this->open(View::UPDATE);
    }

    public function updated(UpdateResult $result): void
    {
        $this->results[] = $result;
        $row             = $this->row($result->project);

        if ($row !== null) {
            $row->update = $result;
            // Leaves the failed ones selected for another attempt
            $row->selected = $result->status === UpdateStatus::FAILED;
        }
    }

    public function updateEnded(?string $message = null): void
    {
        $this->isUpdating = false;
        $this->running    = [];
        $this->message    = $message;
    }

    public function handleKey(string $key): ?Action
    {
        if ($key === Key::CLOSED) {
            return $this->isUpdating ? Action::STOP_UPDATE : Action::QUIT;
        }

        if ($this->isUpdating) {
            return $this->handleKeyWhileUpdating($key);
        }

        $this->message = null;

        if ($key === Key::CTRL_C) {
            return Action::QUIT;
        }

        return match ($this->view) {
            View::LIST    => $this->searching ? $this->handleSearchKey($key) : $this->handleListKey($key),
            View::DETAILS => $this->handleDetailsKey($key),
            View::CONFIRM => $this->handleConfirmKey($key),
            View::UPDATE  => $this->handleResultsKey($key),
        };
    }

    private function handleListKey(string $key): ?Action
    {
        $last = max(0, count($this->visibleRows()) - 1);

        switch ($key) {
            case Key::UP:
            case 'k':
                $this->cursor = max(0, $this->cursor - 1);
                break;
            case Key::DOWN:
            case 'j':
                $this->cursor = min($last, $this->cursor + 1);
                break;
            case Key::PAGE_UP:
                $this->cursor = max(0, $this->cursor - self::PAGE);
                break;
            case Key::PAGE_DOWN:
                $this->cursor = min($last, $this->cursor + self::PAGE);
                break;
            case Key::HOME:
                $this->cursor = 0;
                break;
            case Key::END:
                $this->cursor = $last;
                break;
            case ' ':
                if ($this->current() !== null) {
                    $this->current()->selected = !$this->current()->selected;
                }
                break;
            case 'a':
                $this->toggleAll();
                break;
            case '/':
                $this->searching = true;
                break;
            case Key::ESCAPE:
                $this->search = '';
                $this->cursor = 0;
                break;
            case Key::ENTER:
                if ($this->current() !== null) {
                    $this->open(View::DETAILS);
                }
                break;
            case 'q':
                return Action::QUIT;
            default:
                return $this->commonAction($key);
        }

        return null;
    }

    private function handleSearchKey(string $key): null
    {
        if ($key === Key::ENTER || $key === Key::DOWN) {
            $this->searching = false;
        } elseif ($key === Key::ESCAPE) {
            $this->searching = false;
            $this->search    = '';
        } elseif ($key === Key::BACKSPACE) {
            $this->search = mb_substr($this->search, 0, -1);
        } elseif (mb_strlen($key) === 1) {
            $this->search .= $key;
        }

        $this->cursor = 0;

        return null;
    }

    private function handleDetailsKey(string $key): ?Action
    {
        if (in_array($key, [Key::ESCAPE, Key::ENTER, Key::BACKSPACE, 'q'], true)) {
            $this->open(View::LIST);

            return null;
        }

        return $this->handleScrollKey($key) ? null : $this->commonAction($key);
    }

    private function handleConfirmKey(string $key): ?Action
    {
        if (in_array($key, [Key::ESCAPE, 'n', 'q'], true) || ($key === Key::ENTER && $this->updatable() === [])) {
            $this->open(View::LIST);

            return null;
        }

        if (in_array($key, [Key::ENTER, 'y'], true) && $this->updatable() !== []) {
            return Action::START_UPDATE;
        }

        // Turning one off is only possible while the other is on
        if ($this->npm && $key === '1' && ($this->updateNpm || !$this->updateComposer)) {
            $this->updateComposer = !$this->updateComposer;

            return Action::CHANGE_MANAGERS;
        }

        if ($this->npm && $key === '2' && ($this->updateComposer || !$this->updateNpm)) {
            $this->updateNpm = !$this->updateNpm;

            return Action::CHANGE_MANAGERS;
        }

        $this->handleScrollKey($key);

        return null;
    }

    private function handleResultsKey(string $key): null
    {
        if (in_array($key, [Key::ESCAPE, Key::ENTER, 'q'], true)) {
            $this->open(View::LIST);
        } else {
            $this->handleScrollKey($key);
        }

        return null;
    }

    private function handleKeyWhileUpdating(string $key): ?Action
    {
        if ($key !== Key::CTRL_C) {
            $this->handleScrollKey($key);

            return null;
        }

        if ($this->stopPressed) {
            return Action::STOP_UPDATE;
        }

        $this->stopPressed = true;
        $this->message     = 'Stopping now can leave projects half updated. Press Ctrl+C again to stop anyway.';

        return null;
    }

    private function handleScrollKey(string $key): bool
    {
        $change = match ($key) {
            Key::UP, 'k'   => -1,
            Key::DOWN, 'j' => 1,
            Key::PAGE_UP   => -self::PAGE,
            Key::PAGE_DOWN => self::PAGE,
            Key::HOME      => -PHP_INT_MAX,
            // Far enough for any content. The view limits it to what there is.
            Key::END       => 1_000_000,
            default        => 0,
        };

        $this->scroll = max(0, $this->scroll + $change);

        return $change !== 0;
    }

    private function commonAction(string $key): ?Action
    {
        return match ($key) {
            'u'     => Action::PREVIEW_UPDATE,
            's'     => Action::PREVIEW_SECURITY_UPDATE,
            'r'     => Action::REFRESH,
            default => null,
        };
    }

    private function toggleAll(): void
    {
        $rows   = $this->visibleRows();
        $select = in_array(false, array_column($rows, 'selected'), true);

        foreach ($rows as $row) {
            $row->selected = $select;
        }
    }

    private function open(View $view): void
    {
        $this->view   = $view;
        $this->scroll = 0;
    }
}
