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

    /** Which projects the list shows */
    public ProjectFilter $filter = ProjectFilter::ALL;

    /** Which vulnerabilities the open project's page shows */
    public FindingFilter $findings;

    /** The highlighted project, which stays highlighted when the list changes */
    private ?ProjectRow $highlighted = null;

    /** The project whose page is open, also when the filter no longer matches it */
    private ?ProjectRow $opened = null;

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
        $this->rows     = array_map(static fn (Project $project) => new ProjectRow($project), $projects);
        $this->findings = new FindingFilter();
    }

    /**
     * @return list<ProjectRow> Rows that match the filter and the search
     */
    public function visibleRows(): array
    {
        return array_values(array_filter(
            $this->rows,
            fn (ProjectRow $row) => $this->filter->matches($row)
                && ($this->search === '' || mb_stripos($row->project->name, $this->search) !== false),
        ));
    }

    public function current(): ?ProjectRow
    {
        return $this->view === View::DETAILS ? $this->opened : $this->visibleRows()[$this->cursor] ?? null;
    }

    /**
     * Results of checks add projects to a filtered list, or remove them. Keeps the same one highlighted.
     */
    public function settle(): void
    {
        $rows         = $this->visibleRows();
        $index        = array_search($this->highlighted, $rows, true);
        $this->cursor = $index !== false ? $index : max(0, min($this->cursor, count($rows) - 1));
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

        $action = match ($this->view) {
            View::LIST    => $this->searching ? $this->handleSearchKey($key) : $this->handleListKey($key),
            View::DETAILS => $this->searching ? $this->handleFindingSearchKey($key) : $this->handleDetailsKey($key),
            View::CONFIRM => $this->handleConfirmKey($key),
            View::UPDATE  => $this->handleResultsKey($key),
        };

        $this->highlighted = $this->visibleRows()[$this->cursor] ?? null;

        return $action;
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
            case 'f':
            case 'F':
                $filters      = ProjectFilter::cases();
                $index        = (int) array_search($this->filter, $filters, true);
                $this->filter = $filters[($index + ($key === 'f' ? 1 : -1) + count($filters)) % count($filters)];
                $this->cursor = 0;
                break;
            case Key::ESCAPE:
                $this->search = '';
                $this->filter = ProjectFilter::ALL;
                $this->cursor = 0;
                break;
            case Key::ENTER:
                if ($this->current() !== null) {
                    $this->opened   = $this->current();
                    $this->findings = new FindingFilter();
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
        $this->search = $this->typed($this->search, $key);
        $this->cursor = 0;

        return null;
    }

    private function handleFindingSearchKey(string $key): null
    {
        $this->findings->search = $this->typed($this->findings->search, $key);
        $this->scroll           = 0;

        return null;
    }

    /**
     * The search after a key was pressed. Some keys end typing.
     */
    private function typed(string $search, string $key): string
    {
        if (in_array($key, [Key::ENTER, Key::DOWN, Key::ESCAPE], true)) {
            $this->searching = false;
        }

        return match (true) {
            $key === Key::ESCAPE    => '',
            $key === Key::BACKSPACE => mb_substr($search, 0, -1),
            mb_strlen($key) === 1   => $search . $key,
            default                 => $search,
        };
    }

    private function handleDetailsKey(string $key): ?Action
    {
        $all = [...$this->opened?->audit->findings ?? [], ...$this->opened?->npm->findings ?? []];

        // The first press shows everything again, the second goes back to the list
        if ($key === Key::ESCAPE && $this->findings->isActive()) {
            $this->findings = new FindingFilter();
            $this->scroll   = 0;

            return null;
        }

        if (in_array($key, ['/', 'f', 'F', 'p', 'P'], true)) {
            match ($key) {
                '/'      => $this->searching = true,
                'f', 'F' => $this->findings->nextSeverity($all, $key === 'f' ? 1 : -1),
                'p', 'P' => $this->findings->nextPackage($all, $key === 'p' ? 1 : -1),
            };
            $this->scroll = 0;

            return null;
        }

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
