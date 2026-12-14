<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;
use Orchard\DTO\Project;
use Orchard\Service\TerminalPrompter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

#[RequiresOperatingSystem('Linux|Darwin')]
class TerminalPrompterTest extends TestCase
{
    protected function tearDown(): void
    {
        Prompt::flushState();
        \Mockery::close();
    }

    #[DataProvider('selections')]
    public function testSelectProjects(array $keys, array $expected): void
    {
        Prompt::fake($keys);

        self::assertSame($expected, array_column((new TerminalPrompter())->selectProjects($this->projects()), 'path'));
    }

    public static function selections(): array
    {
        return [
            'nothing'            => [[Key::ENTER], []],
            'first'              => [[Key::DOWN, Key::SPACE, Key::ENTER], ['/a/api']],
            'kept in scan order' => [[Key::DOWN, Key::DOWN, Key::SPACE, Key::UP, Key::SPACE, Key::ENTER], ['/a/api', '/b/api']],
            'all'                => [[Key::DOWN, Key::CTRL_A, Key::ENTER], ['/a/api', '/b/api', '/shop']],
            'searched by name'   => [['S', 'h', 'o', Key::DOWN, Key::SPACE, Key::ENTER], ['/shop']],
            'searched by path'   => [['/', 'b', Key::DOWN, Key::SPACE, Key::ENTER], ['/b/api']],
            'cancelled'          => [[Key::DOWN, Key::SPACE, Key::CTRL_C], []],
        ];
    }

    public function testSelectionShowsGitState(): void
    {
        Prompt::fake([Key::ENTER]);

        (new TerminalPrompter())->selectProjects($this->projects());

        Prompt::assertStrippedOutputContains('shop [dirty] (/shop)');
    }

    #[DataProvider('confirmations')]
    public function testConfirm(array $keys, bool $default, bool $expected): void
    {
        Prompt::fake($keys);

        self::assertSame($expected, (new TerminalPrompter())->confirm('Continue?', $default));
    }

    public static function confirmations(): array
    {
        return [
            'default yes' => [[Key::ENTER], true, true],
            'default no'  => [[Key::ENTER], false, false],
            'answered'    => [['n', Key::ENTER], true, false],
            'cancelled'   => [[Key::CTRL_C], true, false],
        ];
    }

    public function testIsNotUsedWithoutTerminal(): void
    {
        self::assertFalse(TerminalPrompter::isSupported(new BufferedOutput(decorated: true)));
    }

    private function projects(): array
    {
        return [
            new Project('api', '/a/api', null, null, true, true),
            new Project('api', '/b/api', null, null, true, true),
            new Project('shop', '/shop', null, null, true, false),
        ];
    }
}
