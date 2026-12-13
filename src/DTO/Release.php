<?php

declare(strict_types=1);

namespace Orchard\DTO;

use Orchard\Exception\OrchardException;

final readonly class Release
{
    public function __construct(
        public string $version,
        public string $downloadUrl,
        public string $sha256,
    ) {}

    /**
     * @param array<string, mixed> $data A release from the GitHub REST API
     * @throws OrchardException if it has no PHAR, or no checksum to verify it with
     */
    public static function fromGitHub(array $data): self
    {
        $version = ltrim((string) ($data['tag_name'] ?? ''), 'v');

        if ($version === '') {
            throw OrchardException::updateFailed('GitHub returned an unexpected response');
        }

        foreach ($data['assets'] ?? [] as $asset) {
            if (!str_ends_with($asset['name'], '.phar')) {
                continue;
            }

            if (preg_match('/^sha256:([0-9a-f]{64})$/', (string) ($asset['digest'] ?? ''), $matches) !== 1) {
                throw OrchardException::updateFailed(sprintf('release %s has no SHA-256 checksum to verify the download', $version));
            }

            return new self($version, $asset['browser_download_url'], $matches[1]);
        }

        throw OrchardException::updateFailed(sprintf('release %s does not contain a PHAR', $version));
    }
}
