<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\DTO\Project;
use Orchard\Service\ProjectSelector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Exception\InvalidArgumentException;

class ProjectSelectorTest extends TestCase
{
    /** Paths of the available projects, by number */
    private const PATHS = ['/a/api', '/b/api', '/my app', '/shop', '/1'];

    #[DataProvider('answers')]
    public function testSelect(string $answer, array $expected): void
    {
        self::assertSame($expected, array_column($this->select($answer), 'path'));
    }

    public static function answers(): array
    {
        return [
            'number'                     => ['3', ['/shop']],
            'name'                       => ['shop', ['/shop']],
            'name with spaces'           => ['my app', ['/my app']],
            'same name, by number'       => ['1', ['/b/api']],
            'mixed, kept in scan order'  => [' shop , 0 ', ['/a/api', '/shop']],
            'repeated'                   => ['shop,3,shop', ['/shop']],
            'trailing comma'             => ['shop,', ['/shop']],
            'empty'                      => ['', []],
        ];
    }

    public function testRejectsUnknownProject(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No project matches "nope".');

        $this->select('shop, nope');
    }

    public function testRejectsAmbiguousName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Use a number instead: 0, 1.');

        $this->select('api');
    }

    private function select(string $answer): array
    {
        $projects = array_map(
            static fn (string $path) => new Project(basename($path), $path, null, null, true, true),
            self::PATHS,
        );

        return (new ProjectSelector())->select($projects, $answer);
    }
}
