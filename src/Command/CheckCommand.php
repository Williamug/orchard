<?php

declare(strict_types=1);

namespace Orchard\Command;

use Orchard\DTO\Alert;
use Orchard\DTO\Config;
use Orchard\Service\AlertDetector;
use Orchard\Service\AuditRunner;
use Orchard\Service\CheckHistory;
use Orchard\Service\ConfigLoader;
use Orchard\Service\Notifier;
use Orchard\Service\NpmAuditRunner;
use Orchard\Service\ProjectScanner;
use Orchard\Service\Reporter;
use Orchard\Ui\Logo;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'check',
    description: 'Check all projects and report only what is new since the last check, with a desktop notification. Made to run every day: see "orchard schedule".',
)]
class CheckCommand extends ProjectCommand
{
    // Projects named in one notification
    private const NOTIFIED = 2;

    /** Raised when the JSON output changes in a way that its readers, such as the menu bar app, must know */
    public const JSON_FORMAT = 1;

    private const SEVERITIES = ['critical', 'high', 'medium', 'low', 'unknown'];

    public function __construct(
        ConfigLoader $configLoader,
        ProjectScanner $scanner,
        Reporter $reporter,
        private readonly AuditRunner $runner,
        private readonly NpmAuditRunner $npmRunner,
        private readonly AlertDetector $detector,
        private readonly CheckHistory $history,
        private readonly Notifier $notifier,
    ) {
        parent::__construct($configLoader, $scanner, $reporter);
    }

    protected function configure(): void
    {
        parent::configure();

        $this
            ->addOption('no-npm', null, InputOption::VALUE_NONE, 'Only check Composer packages, not JavaScript packages')
            ->addOption('no-notify', null, InputOption::VALUE_NONE, 'Do not show a desktop notification')
            ->addOption('last', null, InputOption::VALUE_NONE, 'Show what the last check found, without checking again');
    }

    protected function handle(InputInterface $input, OutputInterface $output, Config $config, bool $json): int
    {
        if ($input->getOption('last')) {
            return $this->showLast($output, $json);
        }

        $projects = $this->findProjects($input, $config);
        $useNpm   = !$input->getOption('no-npm') && $this->npmRunner->isAvailable();
        $audits   = [];
        $npm      = [];
        $failed   = 0;

        foreach ($projects as $index => $project) {
            $audits[$index] = $this->runner->check($project, $config->timeout);

            if ($useNpm && $this->npmRunner->applies($project)) {
                $npm[$index] = $this->npmRunner->check($project, $config->timeout);
            }

            $failed += (int) ($audits[$index]->error !== null || ($npm[$index] ?? null)?->error !== null);
        }

        $previous = $this->history->load();
        $state    = $this->detector->state($projects, $audits, $npm, $previous);
        $alerts   = $previous !== null ? $this->detector->compare($state, $previous) : [];
        $affected = count(array_filter($state, static fn (array $project) => $project['problems'] !== []));

        $this->history->save($state, $previous);

        [$title, $message] = $previous === null
            ? $this->firstCheck(count($projects), $affected)
            : $this->notification($alerts);

        $notified = $title !== null && !$input->getOption('no-notify') && $this->notifier->notify($title, $message);

        if ($json) {
            $output->writeln(json_encode([
                'format'        => self::JSON_FORMAT,
                'checked_at'    => date('c'),
                'first_check'   => $previous === null,
                'projects'      => count($projects),
                'with_problems' => $affected,
                'not_checked'   => $failed,
                'alerts'        => array_map(static fn (Alert $alert) => $alert->toArray(), $alerts),
                'notified'      => $notified,
                'problems'      => $this->problems($state),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            $this->render($output, count($projects), $affected, $failed, $alerts, $previous === null);
        }

        return $alerts === [] ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * What the last check found, as saved. Projects that no longer exist are left out.
     */
    private function showLast(OutputInterface $output, bool $json): int
    {
        $last     = $this->history->load();
        $state    = array_filter($last['projects'] ?? [], static fn (mixed $project, string $path) => is_array($project) && is_dir($path), ARRAY_FILTER_USE_BOTH);
        $problems = $this->problems($state);

        if ($json) {
            $output->writeln(json_encode([
                'format'        => self::JSON_FORMAT,
                'checked_at'    => $last['checked_at'] ?? null,
                'projects'      => count($state),
                'with_problems' => count($problems),
                'problems'      => $problems,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return Command::SUCCESS;
        }

        if ($last === null) {
            $output->writeln('<comment>No check has run yet. Run "orchard check".</comment>');

            return Command::SUCCESS;
        }

        $output->writeln(sprintf(
            '<info>' . Logo::NAME . ' – last check %s</info> – %d of %d project(s) need attention',
            date('Y-m-d H:i T', (int) strtotime((string) ($last['checked_at'] ?? ''))),
            count($problems),
            count($state),
        ));

        foreach ($problems as $project) {
            $output->writeln('');
            $output->writeln(sprintf('<options=bold>%s</>  <fg=gray>%s</>', $project['name'], $project['path']));

            foreach ($project['problems'] as $problem) {
                $output->writeln('  ' . $problem['text']);
            }
        }

        return Command::SUCCESS;
    }

    /**
     * The projects with problems, most severe first, each problem with its package.
     *
     * @param array<string, mixed> $state By path, as AlertDetector::state() makes it
     * @return list<array{name: string, path: string, severity: string|null, problems: list<array<string, string|null>>}>
     */
    private function problems(array $state): array
    {
        $projects = [];

        foreach ($state as $path => $project) {
            $problems = [];

            foreach (is_array($project['problems'] ?? null) ? $project['problems'] : [] as $key => $problem) {
                // Keys are "composer:package:advisory", "npm:package:advisory" or "support:…"
                [$kind, $package] = array_pad(explode(':', (string) $key, 3), 2, null);
                $vulnerable       = in_array($kind, ['composer', 'npm'], true);

                $problems[] = [
                    'type'     => $vulnerable ? 'vulnerability' : 'support',
                    'text'     => (string) ($problem['text'] ?? ''),
                    'severity' => $problem['severity'] ?? null,
                    'manager'  => $vulnerable ? $kind : null,
                    'package'  => $vulnerable ? $package : null,
                ];
            }

            if ($problems === []) {
                continue;
            }

            usort($problems, static fn (array $a, array $b) => self::rank($a['severity']) <=> self::rank($b['severity']) ?: strcmp($a['text'], $b['text']));

            $projects[] = [
                'name'     => (string) ($project['name'] ?? basename((string) $path)),
                'path'     => (string) $path,
                'severity' => $problems[0]['severity'],
                'problems' => $problems,
            ];
        }

        usort($projects, static fn (array $a, array $b) => self::rank($a['severity']) <=> self::rank($b['severity'])
            ?: count($b['problems']) <=> count($a['problems'])
            ?: strcasecmp($a['name'], $b['name']));

        return $projects;
    }

    /**
     * 0 for critical. Problems without a severity, such as support ending, come last.
     */
    private static function rank(?string $severity): int
    {
        $rank = array_search($severity, self::SEVERITIES, true);

        return $rank === false ? ($severity === null ? 9 : 4) : $rank;
    }

    /**
     * @return array{string|null, string}
     */
    private function firstCheck(int $projects, int $affected): array
    {
        if ($projects === 0) {
            return [null, ''];
        }

        return [
            'Orchard is checking your projects',
            sprintf(
                '%s. From now on, you will hear about new problems only.',
                $affected === 0
                    ? sprintf('None of your %d project(s) has a known problem', $projects)
                    : sprintf('%d of %d project(s) need attention', $affected, $projects),
            ),
        ];
    }

    /**
     * @param list<Alert> $alerts
     * @return array{string|null, string}
     */
    private function notification(array $alerts): array
    {
        if ($alerts === []) {
            return [null, ''];
        }

        $lines = array_map(static fn (Alert $alert) => $alert->summary(), array_slice($alerts, 0, self::NOTIFIED));
        $more  = count($alerts) - self::NOTIFIED;

        if ($more > 0) {
            $lines[] = sprintf('and %d more project(s)', $more);
        }

        return [count($alerts) === 1 ? 'Orchard: new problem' : sprintf('Orchard: %d projects have new problems', count($alerts)), implode("\n", $lines)];
    }

    /**
     * @param list<Alert> $alerts
     */
    private function render(OutputInterface $output, int $projects, int $affected, int $failed, array $alerts, bool $first): void
    {
        $output->writeln(sprintf('<info>' . Logo::NAME . ' – %s – checked %d project(s)</info>', date('Y-m-d H:i T'), $projects));

        if ($failed > 0) {
            $output->writeln(sprintf('<comment>%d project(s) could not be checked. Run "orchard audit" to see why.</comment>', $failed));
        }

        if ($first) {
            $output->writeln(sprintf('%d project(s) have known problems. Later checks report only new ones. See them all with "orchard serve".', $affected));
            return;
        }

        if ($alerts === []) {
            $output->writeln('Nothing new since the last check.');
            return;
        }

        foreach ($alerts as $alert) {
            $output->writeln('');
            $output->writeln(sprintf('<options=bold>%s</>  <fg=gray>%s</>', $alert->project, $alert->path));

            foreach ($alert->problems as $problem) {
                $output->writeln('  ' . $problem);
            }
        }

        $output->writeln('');
        $output->writeln('See everything with "orchard serve", and fix vulnerabilities with "orchard update --security".');
    }
}
