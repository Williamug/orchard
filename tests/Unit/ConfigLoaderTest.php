<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\DTO\Config;
use Orchard\Exception\OrchardException;
use Orchard\Service\ConfigLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConfigLoaderTest extends TestCase
{
    private string $home;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/orchard_home_' . uniqid();
        mkdir($this->home);
    }

    protected function tearDown(): void
    {
        @unlink($this->home . '/.orchard.json');
        rmdir($this->home);
    }

    public function testUsesDefaultsWithoutFileOrHomeDirectory(): void
    {
        self::assertEquals(new Config(), (new ConfigLoader($this->home))->load());
        self::assertEquals(new Config(), (new ConfigLoader(null))->load());
    }

    public function testLoadsEverySetting(): void
    {
        $config = $this->load('{
            "base_path": "/srv/sites", "parallel": 4, "recursive": true, "exclude": ["old"],
            "timeout": 300, "auto_branch": true, "branch_prefix": "chore/deps",
            "checks": ["php artisan test"], "npm": true
        }');

        self::assertEquals(new Config(['/srv/sites'], 4, true, ['old'], 300, true, 'chore/deps', ['php artisan test'], true), $config);
    }

    public function testMissingSettingsKeepTheirDefaults(): void
    {
        self::assertEquals(new Config(parallel: 8), $this->load('{"parallel": 8}'));
        self::assertEquals(new Config(), $this->load('{}'));
    }

    #[DataProvider('basePaths')]
    public function testExpandsHomeDirectoryInBasePath(string $configured, string $suffix): void
    {
        self::assertSame([$this->home . $suffix, '/srv'], $this->load(json_encode(['base_path' => [$configured, '/srv']]))->basePaths);
    }

    public static function basePaths(): array
    {
        return [['~', ''], ['~/Sites', '/Sites']];
    }

    public function testDoesNotExpandOtherUsersHomeDirectory(): void
    {
        self::assertSame(['~bob/Sites'], $this->load('{"base_path": "~bob/Sites"}')->basePaths);
    }

    public function testSavingFoldersKeepsOtherSettings(): void
    {
        $loader = new ConfigLoader($this->home);
        $file   = $this->home . '/.orchard.json';
        $loader->saveBasePaths([$this->home . '/Sites']);
        self::assertSame("{\n    \"base_path\": \"~/Sites\"\n}\n", file_get_contents($file));

        file_put_contents($file, '{"checks": ["php artisan test"], "exclude": []}');
        $loader->saveBasePaths([$this->home . '/Sites', '/srv'], true);
        self::assertSame(
            ['base_path' => ['~/Sites', '/srv'], 'checks' => ['php artisan test'], 'exclude' => [], 'recursive' => true],
            json_decode((string) file_get_contents($file), true),
        );

        $loader->saveBasePaths([]);
        self::assertSame([], $loader->load()->basePaths);
        self::assertSame(['php artisan test'], $loader->load()->checks);
    }

    public function testSavingLeavesABrokenFileAlone(): void
    {
        file_put_contents($this->home . '/.orchard.json', '{bad');

        try {
            (new ConfigLoader($this->home))->saveBasePaths(['/srv']);
            self::fail('Should not save');
        } catch (OrchardException) {
            self::assertSame('{bad', file_get_contents($this->home . '/.orchard.json'));
        }
    }

    #[DataProvider('invalidFiles')]
    public function testRejectsInvalidFile(string $json, string $message): void
    {
        $this->expectException(OrchardException::class);
        $this->expectExceptionMessage($message);

        $this->load($json);
    }

    public static function invalidFiles(): array
    {
        return [
            'malformed'           => ['{bad', 'is not valid JSON'],
            'empty'               => ['', 'is not valid JSON'],
            'list'                => ['["app"]', 'must contain a JSON object'],
            'scalar'              => ['5', 'must contain a JSON object'],
            'misspelled setting'  => ['{"exlude": ["app"]}', 'unknown setting "exlude"'],
            'base_path type'      => ['{"base_path": null}', '"base_path" must be a path'],
            'base_path no list'   => ['{"base_path": []}', '"base_path" must be a path, or a list of paths'],
            'base_path empty'     => ['{"base_path": ["~/a", ""]}', '"base_path" must be a path, or a list of paths'],
            'parallel zero'       => ['{"parallel": 0}', '"parallel" must be a whole number of 1 or more'],
            'parallel string'     => ['{"parallel": "4"}', '"parallel" must be a whole number'],
            'recursive type'      => ['{"recursive": "yes"}', '"recursive" must be true or false'],
            'exclude string'      => ['{"exclude": "app"}', '"exclude" must be a list of project names'],
            'exclude mixed list'  => ['{"exclude": ["app", 1]}', '"exclude" must be a list of project names'],
            'negative timeout'    => ['{"timeout": -1}', '"timeout" must be a whole number of seconds'],
            'auto_branch type'    => ['{"auto_branch": 1}', '"auto_branch" must be true or false'],
            'npm type'            => ['{"npm": "yes"}', '"npm" must be true or false'],
            'checks string'       => ['{"checks": "php artisan test"}', '"checks" must be a list of commands'],
            'empty check'         => ['{"checks": [" "]}', '"checks" must be a list of commands'],
            'empty branch_prefix' => ['{"branch_prefix": ""}', '"branch_prefix" must be a branch name prefix'],
        ];
    }

    private function load(string $json): Config
    {
        file_put_contents($this->home . '/.orchard.json', $json);

        return (new ConfigLoader($this->home))->load();
    }
}
