<?php

/**
 * Refreshes src/Resources/support.json from endoflife.date. Run it before a release:
 *
 *     composer support-data
 */

declare(strict_types=1);

$products = ['laravel' => '6', 'php' => '7.0'];
$data     = ['source' => 'https://endoflife.date', 'updated' => gmdate('Y-m-d')];

foreach ($products as $product => $oldest) {
    $json = file_get_contents('https://endoflife.date/api/' . $product . '.json', context: stream_context_create([
        'http' => ['timeout' => 15, 'user_agent' => 'orchard-support-data'],
    ]));

    if ($json === false) {
        fwrite(STDERR, "Could not download the $product data\n");
        exit(1);
    }

    $cycles = [];

    foreach (json_decode($json, true, flags: JSON_THROW_ON_ERROR) as $cycle) {
        if (version_compare((string) $cycle['cycle'], $oldest, '<')) {
            continue;
        }

        // Dates, or false when it has not been decided
        $date = static fn (mixed $value): ?string => is_string($value) ? $value : null;

        $cycles[(string) $cycle['cycle']] = [
            'released'       => $date($cycle['releaseDate'] ?? null),
            'bug_fixes'      => $date($cycle['support'] ?? null),
            'security_fixes' => $date($cycle['eol'] ?? null),
        ];
    }

    uksort($cycles, static fn (string $a, string $b) => version_compare($b, $a));
    $data[$product] = $cycles;
}

$file = dirname(__DIR__) . '/src/Resources/support.json';
file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

echo "Updated $file\n";
