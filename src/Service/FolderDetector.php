<?php

declare(strict_types=1);

namespace Orchard\Service;

/**
 * Finds the folders where projects probably are, so that nobody has to write them down again.
 */
class FolderDetector
{
    /** Where Herd and Valet keep the folders that were parked, by tool. Relative to the home directory. */
    private const VALET_FILES = [
        'Herd'  => ['Library/Application Support/Herd/config/valet/config.json', '.config/herd/config/valet/config.json'],
        'Valet' => ['.config/valet/config.json', '.valet/config.json'],
    ];

    private const LERD_FILE = '.config/lerd/config.yaml';

    /** Only looked at if none of the tools knows a folder */
    private const USUAL_FOLDERS = ['Sites', 'sites', 'Code', 'code', 'Projects', 'projects', 'Developer', 'dev', 'www', 'src', 'workspace', 'PhpstormProjects'];

    public function __construct(
        private readonly ?string $homeDirectory,
    ) {}

    /**
     * @return array<string, string|null> The tool that uses each folder, or null for a usual place
     */
    public function detect(): array
    {
        if ($this->homeDirectory === null) {
            return [];
        }

        $folders = [];

        foreach (self::VALET_FILES as $tool => $files) {
            foreach ($files as $file) {
                $paths = json_decode((string) @file_get_contents($this->homeDirectory . '/' . $file), true)['paths'] ?? [];

                foreach (is_array($paths) ? array_filter($paths, is_string(...)) : [] as $path) {
                    // Their own folder, with links to single projects
                    if (!str_starts_with(strtr($path, '\\', '/'), strtr(dirname($this->homeDirectory . '/' . $file), '\\', '/') . '/')) {
                        $folders[$path] ??= $tool;
                    }
                }
            }
        }

        foreach ($this->lerdFolders() as $path) {
            $folders[$path] ??= 'Lerd';
        }

        $folders = $this->existing($folders);

        return $folders !== [] ? $folders : $this->existing(array_fill_keys(
            array_map(fn (string $name) => $this->homeDirectory . '/' . $name, self::USUAL_FOLDERS),
            null,
        ));
    }

    /**
     * The list "parked_directories", without needing a YAML parser.
     *
     * @return list<string>
     */
    private function lerdFolders(): array
    {
        $yaml = (string) @file_get_contents($this->homeDirectory . '/' . self::LERD_FILE);

        if (preg_match('/^parked_directories:[ \t]*\R((?:[ \t]*-[ \t].*(?:\R|$))+)/m', $yaml, $list) !== 1) {
            return [];
        }

        preg_match_all('/^[ \t]*-[ \t]+(.+?)[ \t]*$/m', strtr($list[1], ["\r" => '']), $items);

        return array_map(
            fn (string $item) => (string) preg_replace('~^\~(?=/|$)~', $this->homeDirectory, trim($item, '"\'')),
            $items[1],
        );
    }

    /**
     * @param array<string, string|null> $folders
     * @return array<string, string|null> Each directory once: "Sites" and "sites" are the same one on a Mac
     */
    private function existing(array $folders): array
    {
        $seen = [];

        return array_filter($folders, static function (string $path) use (&$seen): bool {
            $stat = is_dir($path) ? @stat($path) : false;

            if ($stat === false) {
                return false;
            }

            $id = $stat['ino'] !== 0 ? $stat['dev'] . ':' . $stat['ino'] : (realpath($path) ?: $path);

            return !isset($seen[$id]) && $seen[$id] = true;
        }, ARRAY_FILTER_USE_KEY);
    }
}
