<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\DTO\AuditResult;
use Orchard\DTO\Project;
use Orchard\DTO\SecurityFinding;
use Orchard\Service\AuditRunner;
use Orchard\Service\LockFileComparer;
use Orchard\Tests\FakesComposer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\TestCase;

#[RequiresOperatingSystem('Linux|Darwin')]
class AuditRunnerTest extends TestCase
{
    use FakesComposer;

    public function testReportsFindingsMostSevereFirst(): void
    {
        $advisory = static fn (?string $severity, ?string $cve = null) => [
            'advisoryId'       => 'PKSA-1',
            'affectedVersions' => '<2.0',
            'title'            => 'Some flaw',
            'cve'              => $cve,
            'link'             => 'https://example.com',
            'severity'         => $severity,
        ];

        $result = $this->check([
            'advisories' => [
                'acme/a' => [$advisory('low'), $advisory('critical', 'CVE-2026-1')],
                // Composer can return an object here, when some advisories are ignored
                'acme/b' => ['1' => $advisory(null)],
            ],
            'abandoned' => ['acme/old' => null],
            'filter'    => ['acme/evil' => [['listName' => 'malware', 'reason' => 'Steals keys', 'constraint' => '*']]],
        ], exitCode: 1);

        self::assertNull($result->error);
        self::assertFalse($result->passed());
        self::assertSame(['malware', 'critical', 'low', 'unknown'], array_column($result->findings, 'severity'));
        self::assertEquals(
            new SecurityFinding('acme/a', 'v1.0', 'critical', 'Some flaw', 'CVE-2026-1', '<2.0', 'https://example.com'),
            $result->findings[1],
        );
        self::assertSame('PKSA-1', $result->findings[2]->id);
        self::assertSame(['acme/old' => null], $result->abandoned);
    }

    public function testAbandonedPackagesAloneArePassed(): void
    {
        // Composer exits with 1 here
        $result = $this->check(['advisories' => [], 'abandoned' => ['acme/old' => 'acme/new'], 'filter' => []], exitCode: 1);

        self::assertTrue($result->passed());
        self::assertSame(['acme/old' => 'acme/new'], $result->abandoned);
    }

    #[DataProvider('failures')]
    public function testFailedCheckIsNotPassed(string $script, string $error, int $timeout = 0): void
    {
        $this->fakeComposer($script);
        $result = $this->audit($timeout);

        self::assertFalse($result->passed());
        self::assertStringContainsString($error, (string) $result->error);
    }

    public static function failures(): array
    {
        return [
            'network error' => ['echo "Could not resolve host" >&2; exit 100', 'Could not resolve host'],
            'unexpected'    => ['echo "hello"', 'unexpected response'],
            'timeout'       => ['exec sleep 10', 'Timed out after 1s', 1],
        ];
    }

    public function testMissingLockFileIsNotPassed(): void
    {
        $result = (new AuditRunner(new LockFileComparer()))->check($this->project());

        self::assertFalse($result->passed());
        self::assertStringContainsString('no composer.lock', (string) $result->error);
    }

    private function check(array $response, int $exitCode): AuditResult
    {
        file_put_contents($this->tmpDir . '/response.json', json_encode($response));
        $this->fakeComposer("cat response.json; exit $exitCode");

        return $this->audit();
    }

    private function audit(int $timeout = 0): AuditResult
    {
        file_put_contents($this->tmpDir . '/composer.lock', '{"packages": [{"name": "acme/a", "version": "v1.0"}]}');

        return (new AuditRunner(new LockFileComparer()))->check($this->project(), $timeout);
    }

    private function project(): Project
    {
        return new Project('app', $this->tmpDir, null, null, true, true);
    }
}
