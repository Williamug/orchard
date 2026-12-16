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

    public static function uiUnavailable(): self
    {
        return new self('The terminal UI needs an interactive terminal, and does not work on Windows. Use the other commands instead.');
    }

    public static function serverFailed(int $port, string $error): self
    {
        return new self(sprintf('Could not listen on port %d (%s). Choose another one with --port.', $port, $error));
    }

    public static function updateFailed(string $error): self
    {
        return new self(sprintf('Self-update failed: %s', $error));
    }

    public static function menuBarFailed(string $error): self
    {
        return new self(sprintf('Menu bar app: %s', $error));
    }

    public static function scanFailed(string $error): self
    {
        return new self(sprintf('Could not scan for projects: %s', $error));
    }

    public static function worktreeFailed(string $error): self
    {
        return new self('Could not prepare a separate copy for the update: ' . $error);
    }

    public static function branchFailed(string $branch, string $error): self
    {
        return new self(sprintf('Could not create branch "%s": %s', $branch, $error));
    }

    public static function scheduleFailed(string $error): self
    {
        return new self('Could not set up the daily check: ' . $error);
    }
}
