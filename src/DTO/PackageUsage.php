<?php

declare(strict_types=1);

namespace Orchard\DTO;

use Composer\Semver\Semver;

/**
 * How one project uses a package.
 */
final readonly class PackageUsage
{
    public const COMPOSER = 'composer';
    public const NPM      = 'npm';

    /**
     * @param string|null $constraint As required in composer.json or package.json, or null if another package needs it
     * @param string|null $installed  As locked, or null without a lock file
     */
    public function __construct(
        public Project $project,
        public string $manager,
        public ?string $constraint,
        public ?string $installed,
        public bool $dev = false,
    ) {}

    public function isDirect(): bool
    {
        return $this->constraint !== null;
    }

    /**
     * Compared with the latest version:
     * - latest
     * - update: a newer version in the same major version, which the constraint allows
     * - pinned: the same, but the constraint does not allow it
     * - upgrade: a newer major version
     * - null: either version is not known
     */
    public function standing(?string $latest): ?string
    {
        if ($latest === null || $this->installed === null) {
            return null;
        }

        $installed = self::normalise($this->installed);
        $newest    = self::normalise($latest);

        return match (true) {
            version_compare($installed, $newest, '>=')       => 'latest',
            self::major($installed) !== self::major($newest) => 'upgrade',
            $this->allows($newest) === false                 => 'pinned',
            default                                          => 'update',
        };
    }

    /**
     * Whether the constraint allows a version, or null if it cannot tell, such as for an npm range Composer does
     * not read, or a package another one requires.
     */
    public function allows(string $version): ?bool
    {
        if ($this->constraint === null) {
            return null;
        }

        try {
            return Semver::satisfies(self::normalise($version), $this->constraint);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(?string $latest): array
    {
        return [
            'project'    => $this->project->name,
            'path'       => $this->project->path,
            'manager'    => $this->manager,
            'constraint' => $this->constraint,
            'installed'  => $this->installed,
            'dev'        => $this->dev,
            'direct'     => $this->isDirect(),
            'standing'   => $this->standing($latest),
        ];
    }

    /**
     * For usort: the oldest installed version first, as those need the most work, then by project name.
     */
    public static function oldestFirst(self $a, self $b): int
    {
        return version_compare(self::normalise($a->installed ?? '999999'), self::normalise($b->installed ?? '999999'))
            ?: strcasecmp($a->project->name, $b->project->name);
    }

    public static function normalise(string $version): string
    {
        return ltrim($version, 'vV');
    }

    /**
     * The part that breaks compatibility: 2 in 2.4.1, but 0.3 in 0.3.1, as Composer and npm read ^0.3.
     */
    public static function major(string $version): string
    {
        $parts = explode('.', self::normalise($version));

        return $parts[0] === '0' && isset($parts[1]) ? '0.' . $parts[1] : $parts[0];
    }
}
