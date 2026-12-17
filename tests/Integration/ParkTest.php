<?php

declare(strict_types=1);

namespace Orchard\Tests\Integration;

use Orchard\Application;
use Orchard\Service\ConfigLoader;
use Orchard\Tests\RemovesDirectories;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * From nothing to a list of projects, without writing a configuration file.
 */
class ParkTest extends TestCase
{
    use RemovesDirectories;

    private string $home;
    private string $before;

    protected function setUp(): void
    {
        $this->before = (string) getcwd();
        mkdir($this->home = sys_get_temp_dir() . '/orchard_park_' . uniqid());
        $this->home = (string) realpath($this->home);
        mkdir($this->home . '/elsewhere');
        chdir($this->home . '/elsewhere');
    }

    protected function tearDown(): void
    {
        chdir($this->before);
        $this->removeDir($this->home);
    }

    public function testParkAndUnparkTheCurrentFolder(): void
    {
        $this->project('work/shop');
        $this->project('clients/blog');
        chdir($this->home . '/work');

        self::assertStringContainsString('is parked – 1 project(s)', $this->run0(['park']));
        self::assertSame('~/work', $this->saved());
        self::assertStringContainsString('was already parked', $this->run0(['park']));

        chdir($this->home . '/elsewhere');
        $this->run0(['park', 'folders' => ['../clients']]);
        self::assertSame(['~/work', '~/clients'], $this->saved());
        self::assertSame(['shop', 'blog'], $this->scan());

        $this->run0(['unpark', 'folders' => ['~/work']]);
        self::assertSame('~/clients', $this->saved());
        self::assertDirectoryExists($this->home . '/work/shop');
    }

    public function testAFolderThatIsGoneCanBeUnparked(): void
    {
        $this->project('work/shop');
        $this->run0(['park', 'folders' => [$this->home . '/work']]);
        $this->removeDir($this->home . '/work');

        [$code, $output] = $this->execute(['scan']);
        self::assertSame(2, $code);
        self::assertStringContainsString('orchard unpark "' . $this->home . '/work"', $output);

        $this->run0(['unpark', 'folders' => [$this->home . '/work']]);
        self::assertNull($this->saved());
    }

    public function testRecursive(): void
    {
        $this->project('work/client/shop');

        self::assertStringContainsString('park --recursive', $this->run0(['park', 'folders' => [$this->home . '/work']]));
        $this->run0(['park', 'folders' => [$this->home . '/work'], '--recursive' => true]);
        self::assertSame(['shop'], $this->scan());

        // Included already, so not listed as another folder
        $this->tool('.config/valet/config.json', json_encode(['paths' => [$this->home . '/work/client']]));
        self::assertStringNotContainsString('Valet', $this->run0(['parked']));
    }

    public function testFoldersOfOtherToolsAreOfferedOnce(): void
    {
        $this->tool('Library/Application Support/Herd/config/valet/config.json', json_encode(['paths' => [
            // Herd's own folder, with links to single projects
            $this->home . '/Library/Application Support/Herd/config/valet/Sites', $this->home . '/work', $this->home . '/empty', $this->home . '/gone',
        ]]));
        $this->tool('.config/lerd/config.yaml', "php:\n  default: \"8.4\"\nparked_directories:\n  - ~/lerd\n  - \"{$this->home}/work\"\nservices:\n  - ~/no\n");
        mkdir($this->home . '/empty');
        $this->project('work/shop');
        $this->project('lerd/blog');

        [, $output] = $this->execute(['scan'], ['no']);
        self::assertMatchesRegularExpression('~\~/work  1 project\(s\), used by Herd\s+\~/lerd  1 project\(s\), used by Lerd~', $output);
        self::assertStringContainsString('orchard park', $output);
        self::assertNull($this->saved());

        [, $output] = $this->execute(['scan'], ['yes']);
        self::assertStringContainsString('Found 2 Laravel project(s)', $output);
        self::assertSame(['~/work', '~/lerd'], $this->saved());

        // Without anyone to answer
        self::assertStringNotContainsString('from now on', $this->run0(['scan']));
    }

    #[TestWith(['scan', ['shop']])]
    #[TestWith(['update', []])]
    public function testWithoutSomeoneToAskOnlyReadingCommandsUseThem(string $command, array $expected): void
    {
        $this->tool('.config/valet/config.json', json_encode(['paths' => [$this->home . '/work']]));
        $this->project('work/shop');

        [, $output] = $this->execute([$command, '--json' => true, '--no-interaction' => true] + ($command === 'update' ? ['--dry-run' => true] : []));
        preg_match_all('/"name": "(\w+)"/', $output, $names);

        self::assertSame($expected, array_values(array_unique($names[1])));
        self::assertNull($this->saved());
    }

    public function testProjectsInTheCurrentFolderComeFirst(): void
    {
        $this->project('Code/shop');
        $this->project('elsewhere/here');

        self::assertSame(['here'], $this->scan());

        // A usual place, because no tool knows one
        mkdir($this->home . '/other');
        chdir($this->home . '/other');
        self::assertSame(['shop'], $this->scan());
    }

    /**
     * @return list<string>
     */
    private function scan(): array
    {
        [, $output] = $this->execute(['scan', '--json' => true]);

        return array_column(json_decode($output, true), 'name');
    }

    /**
     * @param array<array-key, mixed> $command
     */
    private function run0(array $command): string
    {
        [$code, $output] = $this->execute($command);
        self::assertSame(0, $code, $output);

        return $output;
    }

    /**
     * @param array<array-key, mixed> $command Its name first
     * @param list<string>            $answers
     * @return array{int, string}
     */
    private function execute(array $command, array $answers = []): array
    {
        $application = new Application(new ConfigLoader($this->home));
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->setInputs($answers);
        $name = array_shift($command);
        $code = $tester->run(['command' => $name] + $command, ['interactive' => $answers !== []]);

        return [$code, $tester->getDisplay()];
    }

    private function saved(): mixed
    {
        return json_decode((string) @file_get_contents($this->home . '/.orchard.json'), true)['base_path'] ?? null;
    }

    private function project(string $path): void
    {
        $this->tool($path . '/composer.json', '{"require": {"laravel/framework": "^12.0"}}');
    }

    private function tool(string $file, string $content): void
    {
        @mkdir(dirname($this->home . '/' . $file), 0755, true);
        file_put_contents($this->home . '/' . $file, $content);
    }
}
