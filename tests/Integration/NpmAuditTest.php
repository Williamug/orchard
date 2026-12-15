<?php

declare(strict_types=1);

namespace Orchard\Tests\Integration;

use Orchard\Application;
use Orchard\Service\ConfigLoader;
use Orchard\Tests\FakesComposer;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Runs "orchard audit" with replacements for composer and npm.
 */
#[RequiresOperatingSystem('Linux|Darwin')]
class NpmAuditTest extends TestCase
{
    use FakesComposer;

    private const NPM_REPORT = <<<'JSON'
        {
          "auditReportVersion": 2,
          "vulnerabilities": {
            "concurrently": {"name": "concurrently", "severity": "critical", "isDirect": true, "via": ["shell-quote"], "range": "9.2.3"},
            "shell-quote": {"name": "shell-quote", "severity": "critical", "isDirect": false, "via": [
              {"name": "shell-quote", "title": "Command injection", "url": "https://github.com/advisories/GHSA-pqg4-j6r4-53mv", "severity": "critical", "range": ">=1.8.4 <1.11.0"},
              {"name": "shell-quote", "title": "Command injection", "url": "https://github.com/advisories/GHSA-pqg4-j6r4-53mv", "severity": "critical", "range": ">=1.8.4 <1.11.0"}
            ]},
            "postcss": {"name": "postcss", "severity": "moderate", "isDirect": true, "via": [
              {"name": "postcss", "title": "Line return parsing error", "url": "https://github.com/advisories/GHSA-7fh5-64p2-3v2j", "severity": "moderate", "range": "<8.4.31"}
            ]}
          },
          "metadata": {"vulnerabilities": {"total": 3}}
        }
        JSON;

    protected function setUp(): void
    {
        $this->tmpDir       = sys_get_temp_dir() . '/orchard_composer_' . uniqid();
        $this->originalPath = (string) getenv('PATH');
        mkdir($this->tmpDir);
        // Only the fakes, so that a real npm is never used
        putenv('PATH=' . $this->tmpDir . PATH_SEPARATOR . '/usr/bin' . PATH_SEPARATOR . '/bin');

        $this->fakeComposer('echo \'{"advisories": []}\'');
        $this->fakeNpm('cat "$(dirname "$0")/npm-report"; exit 1');
        file_put_contents($this->tmpDir . '/npm-report', self::NPM_REPORT);

        $this->project('web', ['package.json' => '{}', 'package-lock.json' => json_encode(['packages' => [
            ''                                        => ['name' => 'web'],
            'node_modules/shell-quote'                => ['version' => '1.8.4'],
            'node_modules/postcss'                    => ['version' => '8.4.0'],
            'node_modules/concurrently/node_modules/x' => ['version' => '9.9.9'],
        ]])]);
        $this->project('yarn-app', ['package.json' => '{}', 'yarn.lock' => '']);
        $this->project('api', []);
    }

    public function testReportsJavaScriptVulnerabilities(): void
    {
        [$exitCode, $projects] = $this->audit();

        self::assertSame(1, $exitCode);
        self::assertNull($projects['api']['npm']);
        self::assertSame([], $projects['web']['vulnerabilities']);

        $npm = $projects['web']['npm'];
        self::assertTrue($npm['checked']);
        self::assertFalse($npm['failed']);
        self::assertSame(
            [
                ['shell-quote', '1.8.4', 'critical', 'GHSA-pqg4-j6r4-53mv', '>=1.8.4 <1.11.0'],
                ['postcss', '8.4.0', 'medium', 'GHSA-7fh5-64p2-3v2j', '<8.4.31'],
            ],
            array_map(static fn (array $v) => [$v['package'], $v['version'], $v['severity'], $v['id'], $v['affected_versions']], $npm['vulnerabilities']),
        );
    }

    public function testOtherPackageManagersAreNotCheckedButDoNotFail(): void
    {
        $this->fakeNpm('echo \'{"auditReportVersion": 2, "vulnerabilities": {}}\'');

        [$exitCode, $projects] = $this->audit();

        self::assertSame(0, $exitCode);
        self::assertSame(
            ['checked' => false, 'reason' => 'not checked, because it uses yarn.lock. Only npm is supported.'],
            array_intersect_key($projects['yarn-app']['npm'], ['checked' => 0, 'reason' => 0]),
        );
    }

    public function testFailedCheckIsNotPassed(): void
    {
        $this->fakeNpm('echo \'{"error": {"code": "ENOLOCK", "summary": "Lock file is broken"}}\'; exit 1');

        [$exitCode, $projects] = $this->audit();

        self::assertSame(1, $exitCode);
        self::assertSame([true, 'Lock file is broken'], [$projects['web']['npm']['failed'], $projects['web']['npm']['error']]);
    }

    public function testCanBeTurnedOff(): void
    {
        [$exitCode, $projects] = $this->audit(['--no-npm' => true]);

        self::assertSame(0, $exitCode);
        self::assertNull($projects['web']['npm']);
    }

    public function testWithoutNpmOnlyComposerIsChecked(): void
    {
        unlink($this->tmpDir . '/npm');

        [$exitCode, $projects] = $this->audit();
        $display = $this->auditInTerminal();

        self::assertSame(0, $exitCode);
        self::assertNull($projects['web']['npm']);
        self::assertStringContainsString('npm is not installed, so JavaScript packages are not checked.', $display);
    }

    public function testTerminalShowsBothSeparately(): void
    {
        $display = $this->auditInTerminal();

        self::assertStringContainsString("✖ web  2 known problems\n\n  Composer   no known vulnerabilities\n\n  npm        2 problems · 1 critical · 1 medium\n    shell-quote 1.8.4\n      CRITICAL  Command injection\n", $display);
        self::assertStringContainsString("✔ yarn-app  no known vulnerabilities\n  npm not checked, because it uses yarn.lock.", $display);
        self::assertStringContainsString("✔ api  no known vulnerabilities", $display);
        self::assertStringContainsString('1 project(s) with JavaScript packages that npm could not read', $display);
    }

    /**
     * @return array{int, array<string, array<string, mixed>>}
     */
    private function audit(array $options = []): array
    {
        $tester   = $this->tester();
        $exitCode = $tester->run(['command' => 'audit', '--path' => $this->tmpDir . '/fleet', '--json' => true, ...$options]);
        $projects = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);

        return [$exitCode, array_column($projects, null, 'project')];
    }

    private function auditInTerminal(): string
    {
        $tester = $this->tester();
        $tester->run(['command' => 'audit', '--path' => $this->tmpDir . '/fleet'], ['decorated' => false]);

        return $tester->getDisplay();
    }

    private function tester(): ApplicationTester
    {
        $application = new Application(new ConfigLoader(null));
        $application->setAutoExit(false);

        return new ApplicationTester($application);
    }

    /**
     * @param array<string, string> $files
     */
    private function project(string $name, array $files): void
    {
        $path = $this->tmpDir . '/fleet/' . $name;
        mkdir($path, 0755, true);
        file_put_contents($path . '/composer.json', '{"require": {"laravel/framework": "^12.0"}}');
        file_put_contents($path . '/composer.lock', '{"packages": []}');

        foreach ($files as $file => $content) {
            file_put_contents($path . '/' . $file, $content);
        }
    }

    private function fakeNpm(string $script): void
    {
        file_put_contents($this->tmpDir . '/npm', "#!/bin/sh\n" . $script . "\n");
        chmod($this->tmpDir . '/npm', 0755);
    }
}
