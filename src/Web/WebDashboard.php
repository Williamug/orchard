<?php

declare(strict_types=1);

namespace Orchard\Web;

use Orchard\DTO\AuditResult;
use Orchard\DTO\NpmAuditResult;
use Orchard\DTO\OutdatedResult;
use Orchard\DTO\Project;
use Orchard\DTO\SecurityFinding;
use Orchard\Ui\BackgroundChecks;
use Orchard\Ui\ProjectRow;

/**
 * Answers requests for the dashboard page and its data.
 */
class WebDashboard
{
    private const ASSETS = [
        '/'         => ['index.html', 'text/html; charset=utf-8'],
        '/app.css'  => ['app.css', 'text/css; charset=utf-8'],
        '/app.js'   => ['app.js', 'text/javascript; charset=utf-8'],
        '/theme.js' => ['theme.js', 'text/javascript; charset=utf-8'],
        '/favicon.svg' => ['favicon.svg', 'image/svg+xml'],
    ];

    /** @var array<string, ProjectRow> By project path */
    private array $rows = [];

    private int $checkedAt = 0;

    /** Differs each time Orchard starts, so that open pages know when to load the new version */
    private readonly string $instance;

    /**
     * @param \Closure(): list<Project> $findProjects
     */
    public function __construct(
        private readonly \Closure $findProjects,
        private readonly BackgroundChecks $checks,
        private readonly string $path,
        private readonly bool $recursive,
    ) {
        $this->instance = bin2hex(random_bytes(8));
    }

    /**
     * Look for projects and check all of them again.
     *
     * @return int Number of projects
     */
    public function refresh(): int
    {
        $this->checks->stop();
        $this->rows      = [];
        $this->checkedAt = time();

        foreach (($this->findProjects)() as $project) {
            $this->rows[$project->path]            = new ProjectRow($project);
            $this->rows[$project->path]->checksNpm = $this->checks->add($project);
        }

        return count($this->rows);
    }

    /**
     * Process finished checks.
     *
     * @return int Number of checks that have not finished
     */
    public function update(): int
    {
        foreach ($this->checks->poll() as [$project, $result]) {
            $row = $this->rows[$project->path] ?? null;

            match (true) {
                $row === null                     => null,
                $result instanceof AuditResult    => $row->audit = $result,
                $result instanceof NpmAuditResult => $row->npm = $result,
                default                           => $row->outdated = $result,
            };
        }

        return $this->checks->remaining();
    }

    public function handle(Request $request): Response
    {
        if ($request->path === '/refresh') {
            if ($request->method !== 'POST') {
                return new Response(405, 'Method not allowed');
            }

            // Other websites can send a plain POST, but not one with a custom header
            if (!isset($request->headers['x-orchard'])) {
                return new Response(403, 'Missing header');
            }

            $this->refresh();

            return new Response(202, 'Checking');
        }

        if ($request->path !== '/data.json' && !isset(self::ASSETS[$request->path])) {
            return new Response(404, 'Not found');
        }

        if ($request->method !== 'GET') {
            return new Response(405, 'Method not allowed');
        }

        if ($request->path === '/data.json') {
            return new Response(200, $this->data(), 'application/json');
        }

        [$file, $type] = self::ASSETS[$request->path];

        return new Response(200, (string) file_get_contents(__DIR__ . '/assets/' . $file), $type);
    }

    private function data(): string
    {
        return json_encode([
            'instance'   => $this->instance,
            'checked_at' => $this->checkedAt,
            'remaining'  => $this->checks->remaining(),
            'path'       => $this->path,
            'recursive'  => $this->recursive,
            'projects'   => array_map(fn (ProjectRow $row) => [
                'name'            => $row->project->name,
                'path'            => $row->project->path,
                'laravel'         => $row->project->laravelVersion,
                'php'             => $row->project->phpConstraint,
                'support'         => [
                    'laravel' => $row->project->laravelSupport?->toArray(),
                    'php'     => $row->project->phpSupport?->toArray(),
                ],
                'git'             => $row->project->gitStatus(),
                'last_commit'     => $row->project->lastCommit,
                'updated'         => $row->project->packagesUpdated,
                'uncommitted'     => $row->project->uncommittedFiles,
                'pending'         => $row->project->pendingUpdates,
                'outdated'        => $this->outdated($row->outdated),
                'vulnerabilities' => $this->vulnerabilities($row->audit),
                'npm'             => $row->checksNpm ? $this->npm($row->npm) : null,
            ], array_values($this->rows)),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * @return array<string, mixed>|null Null while it is being checked
     */
    private function outdated(?OutdatedResult $result): ?array
    {
        return $result === null ? null : [
            'error'    => $result->failed ? $result->errorOutput : null,
            'packages' => array_map(static fn (array $package) => [
                'name'     => $package['name'],
                'version'  => $package['version'] ?? null,
                'latest'   => $package['latest'] ?? null,
                // Allowed by the version constraint in composer.json
                'in_range' => ($package['latest-status'] ?? '') !== 'update-possible',
            ], $result->packages),
        ];
    }

    /**
     * @return array<string, mixed>|null Null while it is being checked
     */
    private function vulnerabilities(?AuditResult $result): ?array
    {
        return $result === null ? null : [
            'error'     => $result->error,
            'findings'  => $this->findings($result->findings),
            'abandoned' => array_map(
                static fn (string $package, ?string $replacement) => ['package' => $package, 'replacement' => $replacement],
                array_keys($result->abandoned),
                array_values($result->abandoned),
            ),
        ];
    }

    /**
     * @return array<string, mixed> Only checking is true while npm is running
     */
    private function npm(?NpmAuditResult $result): array
    {
        return [
            'checking'    => $result === null,
            'error'       => $result?->error,
            'not_checked' => $result?->notChecked,
            'findings'    => $this->findings($result->findings ?? []),
        ];
    }

    /**
     * @param list<SecurityFinding> $findings
     * @return list<array<string, string|null>>
     */
    private function findings(array $findings): array
    {
        return array_map(static fn (SecurityFinding $finding) => [
            'package'  => $finding->package,
            'version'  => $finding->version,
            'severity' => $finding->severity,
            'title'    => $finding->title,
            'id'       => $finding->id,
            'affected' => $finding->affectedVersions,
            'link'     => $finding->link,
        ], $findings);
    }

}
