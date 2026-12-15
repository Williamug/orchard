<?php

declare(strict_types=1);

namespace Orchard\DTO;

final readonly class PackageChange
{
    public const COMPOSER = 'composer';
    public const NPM      = 'npm';

    public function __construct(
        public string $name,
        /** Null if the package was added */
        public ?string $from,
        /** Null if the package was removed */
        public ?string $to,
        /** Whether the project requires the package itself */
        public bool $direct,
        /** composer or npm */
        public string $manager = self::COMPOSER,
    ) {}
}
