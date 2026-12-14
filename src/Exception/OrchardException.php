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

    public static function pullRequestsUnavailable(): self
    {
        return new self('Pull requests need the GitHub CLI. Install "gh" and run "gh auth login".');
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
}
