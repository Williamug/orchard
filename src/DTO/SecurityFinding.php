<?php

declare(strict_types=1);

namespace Orchard\DTO;

final readonly class SecurityFinding
{
    public function __construct(
        public string $package,
        public ?string $version,
        /** critical, high, medium, low, unknown, or the name of a blocklist such as malware */
        public string $severity,
        public string $title,
        /** CVE number if there is one, otherwise another identifier */
        public ?string $id,
        public ?string $affectedVersions,
        public ?string $link,
    ) {}
}
