<?php

declare(strict_types=1);

namespace Orchard\Tests;

/**
 * Puts a shell script named "composer" first in the PATH. Needs a POSIX shell.
 */
trait FakesComposer
{
    use RemovesDirectories;

    /** Contains the script, and can be used as the project directory */
    private string $tmpDir;
    private string $originalPath;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/orchard_composer_' . uniqid();
        mkdir($this->tmpDir);

        $this->originalPath = (string) getenv('PATH');
        putenv('PATH=' . $this->tmpDir . PATH_SEPARATOR . $this->originalPath);
    }

    protected function tearDown(): void
    {
        putenv('PATH=' . $this->originalPath);
        $this->removeDir($this->tmpDir);
    }

    private function fakeComposer(string $script): void
    {
        file_put_contents($this->tmpDir . '/composer', "#!/bin/sh\n" . $script . "\n");
        chmod($this->tmpDir . '/composer', 0755);
    }
}
