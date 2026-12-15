<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\DTO\AuditResult;
use Orchard\DTO\NpmAuditResult;
use Orchard\DTO\Project;
use Orchard\DTO\SecurityFinding;
use Orchard\DTO\SupportState;
use Orchard\DTO\SupportStatus;
use Orchard\Service\AlertDetector;
use PHPUnit\Framework\TestCase;

class AlertDetectorTest extends TestCase
{
    private AlertDetector $detector;

    protected function setUp(): void
    {
        $this->detector = new AlertDetector();
    }

    public function testReportsOnlyProblemsTheLastCheckDidNotHave(): void
    {
        [$api, $shop] = [$this->project('api'), $this->project('shop', new SupportStatus('Laravel', '10', SupportState::ENDED, '2025-02-04'))];

        $before = ['projects' => $this->detector->state(
            [$api, $shop],
            [new AuditResult($api, [$this->finding('guzzlehttp/guzzle', 'medium', 'CVE-1')]), new AuditResult($shop)],
            [],
        )];

        $now = $this->detector->state(
            [$api, $shop],
            [
                new AuditResult($api, [$this->finding('laravel/framework', 'critical', 'CVE-2'), $this->finding('guzzlehttp/guzzle', 'medium', 'CVE-1')]),
                new AuditResult($shop),
            ],
            [0 => new NpmAuditResult($api, [$this->finding('axios', 'high', 'GHSA-3')])],
            $before,
        );

        $alerts = $this->detector->compare($now, $before);

        self::assertCount(1, $alerts);
        self::assertSame('api', $alerts[0]->project);
        self::assertSame('critical', $alerts[0]->severity);
        self::assertSame(['critical vulnerability in laravel/framework', 'high vulnerability in axios (npm)'], $alerts[0]->problems);
        self::assertSame('api: critical vulnerability in laravel/framework, and 1 more', $alerts[0]->summary());
    }

    public function testSupportEndingIsReportedOnceWhenItBecomesSoonAndOnceWhenItEnds(): void
    {
        $soon  = $this->project('shop', new SupportStatus('Laravel', '12', SupportState::SECURITY, '2027-02-24', endsSoon: true));
        $ended = $this->project('shop', new SupportStatus('Laravel', '12', SupportState::ENDED, '2027-02-24'));

        $first  = ['projects' => $this->detector->state([$this->project('shop')], [new AuditResult($this->project('shop'))], [])];
        $second = $this->detector->state([$soon], [new AuditResult($soon)], []);
        $third  = $this->detector->state([$soon], [new AuditResult($soon)], []);
        $fourth = $this->detector->state([$ended], [new AuditResult($ended)], []);

        self::assertSame(['Laravel 12: security fixes only, until 24 Feb 2027'], $this->detector->compare($second, $first)[0]->problems);
        self::assertSame([], $this->detector->compare($third, ['projects' => $second]));
        self::assertSame(['Laravel 12: no security fixes since 24 Feb 2027'], $this->detector->compare($fourth, ['projects' => $third])[0]->problems);
    }

    public function testAFailedCheckKeepsWhatWasKnownSoNothingIsReportedTwice(): void
    {
        $api    = $this->project('api');
        $before = ['projects' => $this->detector->state([$api], [new AuditResult($api, [$this->finding('laravel/framework', 'high', 'CVE-1')])], [])];

        $failed = $this->detector->state([$api], [new AuditResult($api, error: 'No network')], [], $before);
        $again  = $this->detector->state([$api], [new AuditResult($api, [$this->finding('laravel/framework', 'high', 'CVE-1')])], [], ['projects' => $failed]);

        self::assertSame($before['projects'], $failed);
        self::assertSame([], $this->detector->compare($again, ['projects' => $failed]));
    }

    public function testAProjectFoundForTheFirstTimeReportsItsProblems(): void
    {
        $api    = $this->project('api');
        $now    = $this->detector->state([$api], [new AuditResult($api, [$this->finding('laravel/framework', 'low', null, 'Some title')])], []);
        $alerts = $this->detector->compare($now, ['projects' => []]);

        self::assertSame(['low vulnerability in laravel/framework'], $alerts[0]->problems);
        self::assertArrayHasKey('composer:laravel/framework:Some title', $now['/sites/api']['problems']);
    }

    public function testMostSevereProjectsComeFirst(): void
    {
        $projects = [$this->project('a'), $this->project('b'), $this->project('c', new SupportStatus('PHP', '8.1', SupportState::ENDED))];
        $now      = $this->detector->state($projects, [
            new AuditResult($projects[0], [$this->finding('x/low', 'low', 'CVE-1')]),
            new AuditResult($projects[1], [$this->finding('x/malware', 'malware', 'PKSA-1')]),
            new AuditResult($projects[2]),
        ], []);

        self::assertSame(['b', 'a', 'c'], array_map(static fn ($alert) => $alert->project, $this->detector->compare($now, ['projects' => []])));
    }

    private function project(string $name, ?SupportStatus $laravel = null): Project
    {
        return new Project($name, '/sites/' . $name, 'v12.0.0', '^8.2', true, true, laravelSupport: $laravel);
    }

    private function finding(string $package, string $severity, ?string $id, string $title = 'A problem'): SecurityFinding
    {
        return new SecurityFinding($package, '1.0.0', $severity, $title, $id, null, null);
    }
}
