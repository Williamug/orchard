<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\DTO\PackageUsage;
use Orchard\DTO\Project;
use Orchard\Service\PackageFinder;
use Orchard\Tests\RemovesDirectories;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class PackageFinderTest extends TestCase
{
    use RemovesDirectories;

    private string $dir;
    private Project $project;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/orchard_uses_' . uniqid();
        mkdir($this->dir, 0755, true);
        $this->project = new Project('app', $this->dir, 'v13.0.0', '^8.3', true, true);

        file_put_contents($this->dir . '/composer.json', json_encode([
            'require'     => ['laravel/framework' => '^13.0', 'Livewire/Livewire' => '^3.4'],
            'require-dev' => ['pestphp/pest' => '^4.0'],
        ]));
        file_put_contents($this->dir . '/composer.lock', json_encode([
            'packages'     => [['name' => 'laravel/framework', 'version' => 'v13.2.0'], ['name' => 'symfony/console', 'version' => 'v8.0.1']],
            'packages-dev' => [['name' => 'pestphp/pest', 'version' => 'v4.1.0'], ['name' => 'mockery/mockery', 'version' => '1.6.12']],
        ]));
        file_put_contents($this->dir . '/package.json', json_encode([
            'dependencies'    => ['@inertiajs/vue3' => '^2.0'],
            'devDependencies' => ['vite' => '^7.0'],
        ]));
        file_put_contents($this->dir . '/package-lock.json', json_encode(['packages' => [
            'node_modules/@inertiajs/vue3' => ['version' => '2.1.0'],
            'node_modules/vite'            => ['version' => '7.1.2', 'dev' => true],
            'node_modules/rollup'          => ['version' => '4.50.0', 'dev' => true],
        ]]));
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->dir);
    }

    #[TestWith(['laravel/framework', 'composer', '^13.0', 'v13.2.0', false])]
    #[TestWith(['LIVEWIRE/livewire', 'composer', '^3.4', null, false])]
    #[TestWith(['pestphp/pest', 'composer', '^4.0', 'v4.1.0', true])]
    #[TestWith(['symfony/console', 'composer', null, 'v8.0.1', false])]
    #[TestWith(['mockery/mockery', 'composer', null, '1.6.12', true])]
    #[TestWith(['@inertiajs/vue3', 'npm', '^2.0', '2.1.0', false])]
    #[TestWith(['vite', 'npm', '^7.0', '7.1.2', true])]
    #[TestWith(['rollup', 'npm', null, '4.50.0', true])]
    public function testFindsDirectAndIndirectUse(string $package, string $manager, ?string $constraint, ?string $installed, bool $dev): void
    {
        $usage = (new PackageFinder())->find($this->project, $package);

        self::assertNotNull($usage);
        self::assertSame([$manager, $constraint, $installed, $dev], [$usage->manager, $usage->constraint, $usage->installed, $usage->dev]);
        self::assertSame($constraint !== null, $usage->isDirect());
    }

    public function testAPackageThatIsNotUsed(): void
    {
        self::assertNull((new PackageFinder())->find($this->project, 'spatie/laravel-permission'));
        self::assertNull((new PackageFinder())->find($this->project, 'axios'));
        self::assertNull((new PackageFinder())->find(new Project('none', sys_get_temp_dir() . '/orchard_none_' . uniqid(), null, null, false, false), 'vite'));
    }

    #[TestWith(['vendor/package', 'composer'])]
    #[TestWith(['vite', 'npm'])]
    #[TestWith(['@scope/name', 'npm'])]
    public function testTellsComposerAndNpmNamesApart(string $package, string $manager): void
    {
        self::assertSame($manager, PackageFinder::manager($package));
    }

    #[TestWith(['^3.4', 'v3.4.0', 'v3.4.0', 'latest'])]
    #[TestWith(['^3.4', 'v3.4.0', 'v3.9.1', 'update'])]
    #[TestWith(['3.4.0', 'v3.4.0', 'v3.9.1', 'pinned'])]
    #[TestWith(['~3.4.0', 'v3.4.0', 'v3.9.1', 'pinned'])]
    #[TestWith(['^3.4', 'v3.9.1', 'v4.0.0', 'upgrade'])]
    #[TestWith(['^0.3', '0.3.1', '0.4.0', 'upgrade'])]
    #[TestWith(['^0.3', '0.3.1', '0.3.5', 'update'])]
    #[TestWith([null, '1.0.0', '1.2.0', 'update'])]
    #[TestWith(['not a constraint', '1.0.0', '1.2.0', 'update'])]
    public function testStandingComparesWithTheLatestAndTheConstraint(?string $constraint, string $installed, string $latest, string $expected): void
    {
        $usage = new PackageUsage($this->project, PackageUsage::COMPOSER, $constraint, $installed);

        self::assertSame($expected, $usage->standing($latest));
        self::assertNull($usage->standing(null));
    }
}
