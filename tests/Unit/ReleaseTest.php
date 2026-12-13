<?php

declare(strict_types=1);

namespace Orchard\Tests\Unit;

use Orchard\DTO\Release;
use Orchard\Exception\OrchardException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReleaseTest extends TestCase
{
    public function testReadsPharAsset(): void
    {
        $hash    = str_repeat('a', 64);
        $release = Release::fromGitHub(['tag_name' => 'v1.2.0', 'assets' => [
            self::asset('notes.txt', 'sha256:' . str_repeat('b', 64)),
            self::asset('orchard.phar', 'sha256:' . $hash),
        ]]);

        self::assertEquals(new Release('1.2.0', 'https://example.com/orchard.phar', $hash), $release);
    }

    #[DataProvider('unusableReleases')]
    public function testRejectsUnusableRelease(array $data, string $message): void
    {
        $this->expectException(OrchardException::class);
        $this->expectExceptionMessage($message);

        Release::fromGitHub($data);
    }

    public static function unusableReleases(): array
    {
        return [
            'not a release'    => [['message' => 'Not Found'], 'unexpected response'],
            'no assets'        => [['tag_name' => 'v1.2.0', 'assets' => []], 'does not contain a PHAR'],
            'missing checksum' => [['tag_name' => 'v1.2.0', 'assets' => [self::asset('orchard.phar', null)]], 'no SHA-256 checksum'],
            'other algorithm'  => [['tag_name' => 'v1.2.0', 'assets' => [self::asset('orchard.phar', 'md5:abc')]], 'no SHA-256 checksum'],
        ];
    }

    private static function asset(string $name, ?string $digest): array
    {
        return ['name' => $name, 'digest' => $digest, 'browser_download_url' => 'https://example.com/' . $name];
    }
}
