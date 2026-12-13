<?php

declare(strict_types=1);

namespace Orchard\Tests;

trait RemovesDirectories
{
    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $file) {
            $target = $dir . '/' . $file;

            if (is_dir($target) && !is_link($target)) {
                $this->removeDir($target);
                continue;
            }

            // Windows treats links to directories as directories
            if (PHP_OS_FAMILY === 'Windows' && is_dir($target)) {
                rmdir($target);
                continue;
            }

            // Git marks its objects read-only, and Windows refuses to delete those
            if (PHP_OS_FAMILY === 'Windows') {
                @chmod($target, 0666);
            }

            unlink($target);
        }

        rmdir($dir);
    }
}
