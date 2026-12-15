<?php

declare(strict_types=1);

namespace Orchard\Service;

/**
 * What the last background check found, so that the next one reports only what is new.
 */
final class CheckHistory
{
    public function __construct(private readonly string $file) {}

    public function path(): string
    {
        return $this->file;
    }

    /**
     * @return array<string, mixed>|null Null before the first check, or if the file cannot be read
     */
    public function load(): ?array
    {
        if (!is_file($this->file)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($this->file), true);

        return is_array($data) && is_array($data['projects'] ?? null) ? $data : null;
    }

    /**
     * Keeps projects that were not found this time, for example because a disk was not mounted.
     *
     * @param array<string, mixed>      $projects By path
     * @param array<string, mixed>|null $previous
     */
    public function save(array $projects, ?array $previous, ?int $now = null): void
    {
        $directory = dirname($this->file);

        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Could not create %s', $directory));
        }

        $data = [
            'checked_at' => date('c', $now ?? time()),
            'projects'   => $projects + ($previous['projects'] ?? []),
        ];

        if (file_put_contents($this->file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n") === false) {
            throw new \RuntimeException(sprintf('Could not write %s', $this->file));
        }
    }
}
