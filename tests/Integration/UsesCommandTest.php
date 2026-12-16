<?php

declare(strict_types=1);

namespace Orchard\Tests\Integration;

use Orchard\Command\UsesCommand;
use Orchard\Service\ConfigLoader;
use Orchard\Service\GitGuard;
use Orchard\Service\LaravelDetector;
use Orchard\Service\PackageFinder;
use Orchard\Service\ProjectScanner;
use Orchard\Service\Reporter;
use Orchard\Tests\RemovesDirectories;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * "orchard uses" with a made-up latest version, so no network is needed.
 */
class UsesCommandTest extends TestCase
{
    use RemovesDirectories;

    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/orchard_uses_cmd_' . uniqid();

        foreach (['old' => ['^3.0', 'v3.4.0'], 'new' => ['^4.0', 'v4.1.0'], 'pinned' => ['4.0.0', 'v4.0.0'], 'none' => [null, null]] as $name => [$constraint, $version]) {
            mkdir($this->tmpDir . '/fleet/' . $name, 0755, true);
            file_put_contents($this->tmpDir . "/fleet/$name/composer.json", json_encode(['require' => array_filter([
                'laravel/framework' => '^13.0',
                'livewire/livewire' => $constraint,
            ])]));
            file_put_contents($this->tmpDir . "/fleet/$name/composer.lock", json_encode(['packages' => $version !== null ? [['name' => 'livewire/livewire', 'version' => $version]] : []]));
        }
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    public function testListsProjectsOldestFirstWithAdvice(): void
    {
        [$code, $display] = $this->uses([]);

        self::assertSame(0, $code);
        self::assertStringContainsString('livewire/livewire (composer), latest v4.2.0', $display);
        self::assertMatchesRegularExpression('~old +\^3\.0 +v3\.4\.0 +new major version: 4.*\n.*pinned +4\.0\.0 +v4\.0\.0 +composer\.json stops at an older version.*\n.*new +\^4\.0 +v4\.1\.0 +update available~', str_replace(PHP_EOL, "\n", $display));
        self::assertStringContainsString('3 project(s) use livewire/livewire.', $display);
        self::assertStringContainsString('1 can update within their constraint: "orchard update --package=livewire/livewire"', $display);
        self::assertStringContainsString('1 require an older version: "orchard upgrade livewire/livewire" raises their constraint.', $display);
        self::assertStringContainsString('1 need a new major version, which can break things. Read its upgrade guide, then "orchard upgrade livewire/livewire".', $display);
    }

    public function testJson(): void
    {
        [, $display] = $this->uses(['--json' => true]);
        $json = json_decode($display, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(['livewire/livewire', 'composer', 'v4.2.0'], [$json['package'], $json['manager'], $json['latest']]);
        self::assertSame(['old', 'pinned', 'new'], array_column($json['projects'], 'project'));
        self::assertSame(['upgrade', 'pinned', 'update'], array_column($json['projects'], 'standing'));
    }

    public function testNoProjectUsesIt(): void
    {
        [$code, $display] = $this->uses([], 'spatie/laravel-permission');

        self::assertSame(0, $code);
        self::assertStringContainsString('No project uses spatie/laravel-permission.', $display);
    }

    /**
     * @param array<string, mixed> $options
     * @return array{int, string}
     */
    private function uses(array $options, string $package = 'livewire/livewire'): array
    {
        $finder = new class () extends PackageFinder {
            public function latest(string $package, string $cwd, int $timeout = 60): ?string
            {
                return 'v4.2.0';
            }
        };

        $tester = new CommandTester(new UsesCommand(new ConfigLoader($this->tmpDir), new ProjectScanner(new LaravelDetector(), new GitGuard()), new Reporter(), $finder));
        $code   = $tester->execute(['package' => $package, '--path' => $this->tmpDir . '/fleet', ...$options]);

        return [$code, $tester->getDisplay()];
    }
}
