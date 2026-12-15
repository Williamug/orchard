<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\DTO\SupportState;
use Orchard\Service\SupportPolicy;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class SupportPolicyTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/orchard_support_' . uniqid() . '.json';
        file_put_contents($this->file, json_encode([
            'laravel' => [
                '13' => ['released' => '2026-03-17', 'bug_fixes' => '2027-09-30', 'security_fixes' => '2028-03-17'],
                '12' => ['released' => '2025-02-24', 'bug_fixes' => '2026-08-13', 'security_fixes' => '2027-02-24'],
                '11' => ['released' => '2024-03-12', 'bug_fixes' => '2025-09-03', 'security_fixes' => '2026-03-12'],
                '6'  => ['released' => '2019-09-03', 'bug_fixes' => '2022-01-25', 'security_fixes' => '2022-09-06'],
            ],
            'php' => [
                '8.4' => ['released' => '2024-11-21', 'bug_fixes' => '2026-12-31', 'security_fixes' => '2028-12-31'],
                '8.3' => ['released' => '2023-11-23', 'bug_fixes' => '2025-12-31', 'security_fixes' => '2027-12-31'],
                '8.2' => ['released' => '2022-12-08', 'bug_fixes' => '2024-12-31', 'security_fixes' => '2026-12-31'],
                '8.1' => ['released' => '2021-11-25', 'bug_fixes' => '2023-11-25', 'security_fixes' => '2025-12-31'],
            ],
        ]));
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    public function testLaravelStates(): void
    {
        $policy = new SupportPolicy($this->file, '2026-12-15');

        self::assertSame('supported, bug fixes until 30 Sep 2027', $policy->laravel('v13.43.0')?->describe());
        self::assertSame('security fixes only, until 24 Feb 2027', $policy->laravel('v12.67.0')?->describe());
        self::assertSame('no security fixes since 12 Mar 2026', $policy->laravel('11.54.0')?->describe());
        self::assertNull($policy->laravel(null));
        self::assertNull($policy->laravel('dev-master'));
    }

    public function testVersionsOutsideTheDataAreEndedOrUnknown(): void
    {
        $policy = new SupportPolicy($this->file, '2026-12-15');

        // Laravel 5.8 is older than every release in the data
        self::assertSame(SupportState::ENDED, $policy->laravel('v5.8.38')?->state);
        self::assertSame('no security fixes', $policy->laravel('v5.8.38')?->describe());
        self::assertSame(SupportState::UNKNOWN, $policy->laravel('v14.0.0')?->state);
    }

    public function testSecuritySupportEndingSoonNeedsAttention(): void
    {
        $laravel12 = fn (string $today) => (new SupportPolicy($this->file, $today))->laravel('v12.0.0');

        self::assertFalse($laravel12('2026-11-01')?->needsAttention());
        self::assertTrue($laravel12('2026-12-15')?->needsAttention());
        self::assertTrue($laravel12('2027-02-24')?->needsAttention());
        self::assertSame(SupportState::ENDED, $laravel12('2027-02-24')?->state);
    }

    public function testPhpUsesThePlatformVersionBeforeTheConstraint(): void
    {
        $policy = new SupportPolicy($this->file, '2026-12-15');

        $fromConstraint = $policy->php('^8.1');
        self::assertSame(['8.1', SupportState::ENDED, SupportPolicy::LOWEST], [$fromConstraint?->version, $fromConstraint?->state, $fromConstraint?->basis]);

        $fromPlatform = $policy->php('^8.1', '8.3.0');
        self::assertSame(['8.3', SupportState::SECURITY, SupportPolicy::PLATFORM], [$fromPlatform?->version, $fromPlatform?->state, $fromPlatform?->basis]);

        self::assertNull($policy->php(null));
    }

    #[TestWith(['^8.2', '8.2'])]
    #[TestWith(['^8.2|^8.4', '8.2'])]
    #[TestWith(['^8.4 || ^8.2', '8.2'])]
    #[TestWith(['>=8.1 <9.0', '8.1'])]
    #[TestWith(['<9.0 >=8.3', '8.3'])]
    #[TestWith(['~8.3.0', '8.3'])]
    #[TestWith(['8.*', '8.0'])]
    #[TestWith(['^7.3|^8.0', '7.3'])]
    #[TestWith(['^8', '8.0'])]
    #[TestWith(['*', null])]
    public function testLowestVersionAllowed(string $constraint, ?string $lowest): void
    {
        self::assertSame($lowest, SupportPolicy::lowestVersion($constraint));
    }

    public function testShippedDatesCanBeRead(): void
    {
        $policy = new SupportPolicy(today: '2026-12-15');

        self::assertSame(SupportState::ENDED, $policy->laravel('v10.0.0')?->state);
        self::assertSame(SupportState::ENDED, $policy->php('^7.4')?->state);
    }
}
