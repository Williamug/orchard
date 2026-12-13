<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\DTO\PackageChange;
use Orchard\Service\LockFileComparer;
use Orchard\Tests\RemovesDirectories;
use PHPUnit\Framework\TestCase;

class LockFileComparerTest extends TestCase
{
    use RemovesDirectories;

    private string $dir;
    private LockFileComparer $comparer;

    protected function setUp(): void
    {
        $this->dir      = sys_get_temp_dir() . '/orchard_lock_' . uniqid();
        $this->comparer = new LockFileComparer();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->dir);
    }

    public function testReportsUpdatedAddedAndRemovedPackages(): void
    {
        file_put_contents($this->dir . '/composer.json', '{"require": {"Zeta/Direct": "*"}, "require-dev": {"acme/dev": "*"}}');
        $this->lock(['acme/same' => 'v1', 'acme/old' => 'v1', 'zeta/direct' => 'v1'], ['acme/dev' => 'v1']);
        $before = $this->comparer->snapshot($this->dir);

        $this->lock(['acme/same' => 'v1', 'acme/new' => 'v1', 'zeta/direct' => 'v2'], ['acme/dev' => 'v2']);

        self::assertEquals([
            new PackageChange('acme/dev', 'v1', 'v2', true),
            new PackageChange('zeta/direct', 'v1', 'v2', true),
            new PackageChange('acme/new', null, 'v1', false),
            new PackageChange('acme/old', 'v1', null, false),
        ], $this->comparer->changesSince($before, $this->dir));
    }

    public function testDetectsNewCommitsOnABranch(): void
    {
        $this->lock(['acme/lib' => 'dev-main'], commit: 'aaaaaaa111');
        $before = $this->comparer->snapshot($this->dir);
        $this->lock(['acme/lib' => 'dev-main'], commit: 'bbbbbbb222');

        self::assertEquals(
            [new PackageChange('acme/lib', 'dev-main aaaaaaa', 'dev-main bbbbbbb', false)],
            $this->comparer->changesSince($before, $this->dir),
        );
    }

    public function testMissingOrBrokenLockFileIsEmpty(): void
    {
        self::assertSame([], $this->comparer->snapshot($this->dir));

        file_put_contents($this->dir . '/composer.lock', '{bad');
        self::assertSame([], $this->comparer->snapshot($this->dir));
    }

    private function lock(array $packages, array $devPackages = [], string $commit = 'abcdef0123'): void
    {
        $format = static fn (array $list) => array_map(
            static fn ($name, $version) => ['name' => $name, 'version' => $version, 'source' => ['reference' => $commit]],
            array_keys($list),
            $list,
        );

        file_put_contents(
            $this->dir . '/composer.lock',
            json_encode(['packages' => $format($packages), 'packages-dev' => $format($devPackages)]),
        );
    }
}
