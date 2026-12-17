<?php

declare(strict_types=1);

namespace Orchard\Tests\Integration;

use Orchard\Application;
use Orchard\DTO\Project;
use Orchard\Exception\OrchardException;
use Orchard\Service\AuditRunner;
use Orchard\Service\ConfigLoader;
use Orchard\Service\LockFileComparer;
use Orchard\Service\NpmAuditRunner;
use Orchard\Service\OutdatedRunner;
use Orchard\Tests\FakesComposer;
use Orchard\Ui\BackgroundChecks;
use Orchard\Web\HttpServer;
use Orchard\Web\Request;
use Orchard\Web\Response;
use Orchard\Web\WebDashboard;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Process\Process;

/**
 * Talks to the real server over real connections.
 */
class WebDashboardTest extends TestCase
{
    use FakesComposer;

    /** @var list<Project> */
    private array $projects = [];

    #[TestWith(['/', 'text/html'])]
    #[TestWith(['/app.css', 'text/css'])]
    #[TestWith(['/app.js', 'text/javascript'])]
    #[TestWith(['/theme.js', 'text/javascript'])]
    #[TestWith(['/favicon.svg', 'image/svg+xml'])]
    #[TestWith(['/data.json?x=1', 'application/json'])]
    public function testServesThePage(string $path, string $type): void
    {
        $answer = $this->request("GET $path HTTP/1.1");

        self::assertStringStartsWith('HTTP/1.1 200 OK', $answer);
        self::assertStringContainsString("Content-Type: $type", $answer);
        self::assertStringContainsString("default-src 'none'", $answer);
        self::assertStringNotContainsString('Access-Control', $answer);
    }

    #[TestWith(['GET /../../composer.json HTTP/1.1', 404])]
    #[TestWith(['GET /app.js/../index.html HTTP/1.1', 404])]
    #[TestWith(['POST /data.json HTTP/1.1', 405])]
    #[TestWith(['GET /refresh HTTP/1.1', 405])]
    #[TestWith(['POST /refresh HTTP/1.1', 403])]
    #[TestWith(['nonsense', 400])]
    public function testRefusesEverythingElse(string $line, int $status): void
    {
        self::assertStringStartsWith("HTTP/1.1 $status ", $this->request($line));
    }

    #[TestWith(['evil.example'])]
    #[TestWith(['evil.example:%d'])]
    #[TestWith(['127.0.0.1'])]
    #[TestWith([''])]
    public function testRefusesOtherHostNames(string $host): void
    {
        // Otherwise a website could read the data by pointing its name at this computer
        self::assertStringStartsWith('HTTP/1.1 403 ', $this->request('GET /data.json HTTP/1.1', $host));
    }

    public function testLargeAnswersAndStalledClients(): void
    {
        $server  = new HttpServer(0);
        $stalled = stream_socket_client("tcp://127.0.0.1:{$server->port}");
        fwrite($stalled, 'GET / HT');

        $body   = str_repeat('0123456789', 300_000);
        $answer = $this->exchange($server, static fn (Request $request) => new Response(200, $body), 'GET / HTTP/1.1');

        self::assertStringEndsWith("\r\n\r\n" . $body, $answer);
    }

    public function testTellsWhereItLookedWhenNothingWasFound(): void
    {
        $data = $this->data($this->dashboard());

        self::assertSame([], $data['projects']);
        self::assertSame(['/sites', false], [$data['path'], $data['recursive']]);
    }

    public function testPortInUse(): void
    {
        $server = new HttpServer(0);

        $this->expectException(OrchardException::class);
        $this->expectExceptionMessage('Choose another one with --port');

        new HttpServer($server->port);
    }

    public function testUsesTheNextFreePort(): void
    {
        try {
            $other = new HttpServer(8484);
        } catch (OrchardException) {
            // Something else on this computer already uses it
        }

        $serve = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/bin/orchard', 'serve', '--no-ansi', '--path=' . $this->tmpDir]);
        $serve->setTimeout(20);
        $serve->start();

        try {
            $serve->waitUntil(static fn () => str_contains($serve->getOutput(), 'Press Ctrl+C'));

            self::assertStringContainsString('8484', strtok($serve->getOutput(), "\n") ?: '');
            self::assertMatchesRegularExpression('~open http://127\.0\.0\.1:(?!8484)\d+ in your browser~', $serve->getOutput());
        } finally {
            $serve->stop(1);
        }
    }

    public function testInvalidPort(): void
    {
        $application = new Application(new ConfigLoader(null));
        $application->setAutoExit(false);

        self::assertSame(2, (new ApplicationTester($application))->run(['command' => 'serve', '--port' => 'x', '--path' => $this->tmpDir]));
    }

    #[RequiresOperatingSystem('Linux|Darwin')]
    public function testDataFillsInAndRefreshStartsOver(): void
    {
        file_put_contents($this->tmpDir . '/composer.lock', '{"packages": [{"name": "acme/lib", "version": "1.0"}]}');
        $this->fakeComposer(<<<'SH'
            [ "$1" = audit ] \
                && echo '{"advisories": {"acme/lib": [{"title": "<b>Flaw</b>", "severity": "high"}]}, "abandoned": {"old/pkg": null}}' \
                || echo '{"locked": [{"name": "acme/lib", "version": "1.0", "latest": "2.0", "latest-status": "update-possible"}]}'
            SH);
        $this->projects = [new Project('app', $this->tmpDir, 'v12.0', '^8.2', true, false)];
        $dashboard      = $this->dashboard();

        $data = $this->data($dashboard);
        self::assertSame(2, $data['remaining']);
        self::assertNull($data['projects'][0]['vulnerabilities']);
        self::assertNull($data['projects'][0]['outdated']);

        $this->finishChecks($dashboard);

        $project = $this->data($dashboard)['projects'][0];
        self::assertSame(['app', 'dirty'], [$project['name'], $project['git']]);
        self::assertSame(['last_commit' => null, 'updated' => null, 'uncommitted' => null], array_intersect_key($project, array_flip(['last_commit', 'updated', 'uncommitted'])));
        self::assertSame('high', $project['vulnerabilities']['findings'][0]['severity']);
        self::assertSame('1.0', $project['vulnerabilities']['findings'][0]['version']);
        self::assertSame([['package' => 'old/pkg', 'replacement' => null]], $project['vulnerabilities']['abandoned']);
        self::assertSame(
            [['name' => 'acme/lib', 'version' => '1.0', 'latest' => '2.0', 'in_range' => false]],
            $project['outdated']['packages'],
        );

        $this->projects[] = new Project('new', $this->tmpDir . '/new', null, null, false, false);
        $response         = $dashboard->handle(new Request('POST', '/refresh', ['x-orchard' => '1']));

        self::assertSame(202, $response->status);
        self::assertSame(['app', 'new'], array_column($this->data($dashboard)['projects'], 'name'));
        self::assertSame(4, $this->data($dashboard)['remaining']);
    }

    #[RequiresOperatingSystem('Linux|Darwin')]
    public function testNpmResultsAreIncluded(): void
    {
        file_put_contents($this->tmpDir . '/composer.lock', '{"packages": []}');
        file_put_contents($this->tmpDir . '/package.json', '{}');
        file_put_contents($this->tmpDir . '/package-lock.json', '{"packages": {"node_modules/shell-quote": {"version": "1.8.4"}}}');
        $this->fakeComposer('[ "$1" = audit ] && echo \'{"advisories": []}\' || echo \'{"locked": []}\'');
        file_put_contents($this->tmpDir . '/npm', "#!/bin/sh\necho '{\"vulnerabilities\": {\"shell-quote\": {\"via\": [{\"name\": \"shell-quote\", \"title\": \"Flaw\", \"severity\": \"critical\", \"url\": \"https://github.com/advisories/GHSA-x\"}]}}}'\nexit 1\n");
        chmod($this->tmpDir . '/npm', 0755);

        mkdir($this->tmpDir . '/yarn-app');
        file_put_contents($this->tmpDir . '/yarn-app/package.json', '{}');
        file_put_contents($this->tmpDir . '/yarn-app/yarn.lock', '');
        mkdir($this->tmpDir . '/php-only');

        $this->projects = [
            new Project('app', $this->tmpDir, null, null, true, true),
            new Project('yarn-app', $this->tmpDir . '/yarn-app', null, null, true, true),
            new Project('php-only', $this->tmpDir . '/php-only', null, null, true, true),
        ];
        $dashboard = $this->dashboard(new NpmAuditRunner());

        self::assertSame(['checking' => true, 'error' => null, 'not_checked' => null, 'findings' => []], $this->data($dashboard)['projects'][0]['npm']);

        $this->finishChecks($dashboard);
        $projects = $this->data($dashboard)['projects'];

        self::assertFalse($projects[0]['npm']['checking']);
        self::assertSame(['shell-quote', '1.8.4', 'critical', 'GHSA-x'], array_values(array_intersect_key(
            $projects[0]['npm']['findings'][0],
            ['package' => 0, 'version' => 0, 'severity' => 0, 'id' => 0],
        )));
        self::assertSame('not checked, because it uses yarn.lock. Only npm is supported.', $projects[1]['npm']['not_checked']);
        self::assertNull($projects[2]['npm']);
    }

    private function dashboard(?NpmAuditRunner $npm = null): WebDashboard
    {
        $dashboard = new WebDashboard(
            fn () => $this->projects,
            new BackgroundChecks(new OutdatedRunner(), new AuditRunner(new LockFileComparer()), 4, 0, $npm),
            '/sites',
            false,
        );
        $dashboard->refresh();

        return $dashboard;
    }

    private function finishChecks(WebDashboard $dashboard): void
    {
        $deadline = microtime(true) + 15;

        while ($dashboard->update() > 0) {
            self::assertLessThan($deadline, microtime(true), 'The checks did not finish');
            usleep(20_000);
        }
    }

    private function data(WebDashboard $dashboard): array
    {
        return json_decode($dashboard->handle(new Request('GET', '/data.json'))->body, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param string $host Host header, where %d is the port
     */
    private function request(string $line, string $host = '127.0.0.1:%d'): string
    {
        return $this->exchange(new HttpServer(0), $this->dashboard()->handle(...), $line, $host);
    }

    private function exchange(HttpServer $server, \Closure $handler, string $line, string $host = '127.0.0.1:%d'): string
    {
        $client = stream_socket_client("tcp://127.0.0.1:{$server->port}");
        stream_set_blocking($client, false);
        fwrite($client, $line . "\r\nHost: " . sprintf($host, $server->port) . "\r\n\r\n");

        $answer   = '';
        $deadline = microtime(true) + 10;

        while (!feof($client)) {
            self::assertLessThan($deadline, microtime(true), 'The server did not answer');
            $server->poll($handler, 0.01);
            $answer .= fread($client, 65536);
        }

        return $answer;
    }
}
