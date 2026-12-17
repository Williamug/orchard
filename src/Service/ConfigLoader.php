<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\Config;
use Orchard\Exception\OrchardException;

/**
 * Reads ~/.orchard.json, rejecting anything it does not fully understand. A
 * setting that is silently ignored could lead to updating the wrong projects.
 */
class ConfigLoader
{
    private const FILE_NAME = '.orchard.json';

    public function __construct(
        public readonly ?string $homeDirectory,
    ) {}

    /**
     * @throws OrchardException if the file exists but is not valid
     */
    public function load(): Config
    {
        if ($this->homeDirectory === null) {
            return new Config();
        }

        $file = $this->homeDirectory . '/' . self::FILE_NAME;

        if (!file_exists($file)) {
            return new Config();
        }

        $arguments = [];

        foreach ($this->read($file) as $key => $value) {
            [$argument, $isValid, $expected] = match ($key) {
                'base_path'     => ['basePaths', $this->isPaths($value), 'a path, or a list of paths'],
                'parallel'      => ['parallel', is_int($value) && $value >= 1, 'a whole number of 1 or more'],
                'recursive'     => ['recursive', is_bool($value), 'true or false'],
                'exclude'       => ['exclude', $this->isStringList($value), 'a list of project names'],
                'timeout'       => ['timeout', is_int($value) && $value >= 0, 'a whole number of seconds, or 0 for no limit'],
                'auto_branch'   => ['autoBranch', is_bool($value), 'true or false'],
                'branch_prefix' => ['branchPrefix', is_string($value) && $value !== '', 'a branch name prefix'],
                'npm'           => ['npm', is_bool($value), 'true or false'],
                'checks'        => ['checks', $this->isStringList($value) && !in_array('', array_map('trim', $value), true), 'a list of commands'],
                default         => throw OrchardException::invalidConfig(sprintf('unknown setting "%s" in %s', $key, $file)),
            };

            if (!$isValid) {
                throw OrchardException::invalidConfig(sprintf('"%s" must be %s in %s', $key, $expected, $file));
            }

            $arguments[$argument] = $key === 'base_path' ? array_map($this->expandHome(...), (array) $value) : $value;
        }

        return new Config(...$arguments);
    }

    /**
     * Change where Orchard looks for projects, and keep all other settings.
     *
     * @param list<string> $paths
     * @param bool|null    $recursive Null to keep it as it is
     * @throws OrchardException if the file is not valid, leaving it untouched, or can't be written
     */
    public function saveBasePaths(array $paths, ?bool $recursive = null): void
    {
        if ($this->homeDirectory === null) {
            throw OrchardException::invalidConfig('your home directory is not known, so there is no place to save this');
        }

        $this->load();

        $file     = $this->homeDirectory . '/' . self::FILE_NAME;
        $settings = file_exists($file) ? $this->read($file) : [];
        $paths    = array_map($this->shorten(...), $paths);

        // First in the file, because it matters most
        unset($settings['base_path']);
        $settings = [...match (count($paths)) {
            0       => [],
            1       => ['base_path' => $paths[0]],
            default => ['base_path' => $paths],
        }, ...$settings];

        if ($recursive !== null) {
            $settings['recursive'] = $recursive;
        }

        $json = json_encode((object) $settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        if (@file_put_contents($file, $json . "\n", LOCK_EX) === false) {
            throw OrchardException::invalidConfig(sprintf('cannot write %s', $file));
        }
    }

    /**
     * The path as people write it, with ~ for the home directory.
     */
    public function shorten(string $path): string
    {
        $home = $this->homeDirectory !== null ? rtrim($this->homeDirectory, '/\\') : '';

        foreach ($home !== '' ? array_unique([$home, realpath($home) ?: $home]) : [] as $start) {
            if ($path === $start || (str_starts_with($path, $start) && in_array($path[strlen($start)], ['/', '\\'], true))) {
                $rest = substr($path, strlen($start));

                // Works on Windows too, and needs no escaping in JSON
                return '~' . (DIRECTORY_SEPARATOR === '\\' ? strtr($rest, '\\', '/') : $rest);
            }
        }

        return $path;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function read(string $file): array
    {
        $content = @file_get_contents($file);

        if ($content === false) {
            throw OrchardException::invalidConfig(sprintf('cannot read %s', $file));
        }

        try {
            $data = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw OrchardException::invalidConfig(sprintf('%s is not valid JSON (%s)', $file, $e->getMessage()));
        }

        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw OrchardException::invalidConfig(sprintf('%s must contain a JSON object', $file));
        }

        return $data;
    }

    private function isStringList(mixed $value): bool
    {
        return is_array($value)
            && array_is_list($value)
            && array_filter($value, is_string(...)) === $value;
    }

    private function isPaths(mixed $value): bool
    {
        return is_string($value) ? $value !== '' : $this->isStringList($value) && $value !== [] && !in_array('', $value, true);
    }

    public function expandHome(string $path): string
    {
        return preg_match('~^\~(?=$|[/\\\\])~', $path) === 1
            ? $this->homeDirectory . substr($path, 1)
            : $path;
    }
}
