<?php

declare(strict_types=1);

namespace Orchard\Exception;

class OrchardException extends \RuntimeException
{
    public static function invalidPath(string $path): self
    {
        return new self(sprintf('Path does not exist or is not a directory: %s', $path));
    }

    public static function invalidConfig(string $message): self
    {
        return new self(sprintf('Configuration error: %s', $message));
    }

    public static function updateFailed(string $error): self
    {
        return new self(sprintf('Self-update failed: %s', $error));
    }

    public static function scanFailed(string $error): self
    {
        return new self(sprintf('Could not scan for projects: %s', $error));
    }

    public static function branchFailed(string $branch, string $error): self
    {
        return new self(sprintf('Could not create branch "%s": %s', $branch, $error));
    }

    public static function invalidParallel(int $max): self
    {
        return new self(sprintf('Parallel value must be between 1 and %d (CPU cores × 2).', $max));
    }
}
