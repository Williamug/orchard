<?php

declare(strict_types=1);

namespace Orchard\Service;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Shows a desktop notification, with the tools each system has: osascript on macOS, notify-send on Linux
 * and PowerShell on Windows.
 */
class Notifier
{
    // Shows the title and message without quoting them into the script
    private const MAC_SCRIPT = ['on run argv', 'display notification (item 2 of argv) with title (item 1 of argv)', 'end run'];

    private const WINDOWS_SCRIPT = <<<'PS'
        Add-Type -AssemblyName System.Windows.Forms
        $icon = New-Object System.Windows.Forms.NotifyIcon
        $icon.Icon = [System.Drawing.SystemIcons]::Information
        $icon.BalloonTipTitle = $env:ORCHARD_TITLE
        $icon.BalloonTipText = $env:ORCHARD_MESSAGE
        $icon.Visible = $true
        $icon.ShowBalloonTip(10000)
        Start-Sleep -Seconds 8
        $icon.Dispose()
        PS;

    public function __construct(private readonly string $os = PHP_OS_FAMILY) {}

    public function isAvailable(): bool
    {
        return (new ExecutableFinder())->find($this->tool()) !== null;
    }

    public function notify(string $title, string $message): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        $process = $this->createProcess($title, $message);
        $process->setTimeout(30);
        $process->run();

        return $process->isSuccessful();
    }

    public function createProcess(string $title, string $message): Process
    {
        return match ($this->os) {
            'Darwin'  => new Process(['osascript', ...array_merge(...array_map(static fn (string $line) => ['-e', $line], self::MAC_SCRIPT)), $title, $message]),
            'Windows' => new Process(
                ['powershell', '-NoProfile', '-NonInteractive', '-Command', self::WINDOWS_SCRIPT],
                null,
                ['ORCHARD_TITLE' => $title, 'ORCHARD_MESSAGE' => $message],
            ),
            default   => new Process(['notify-send', '--app-name=Orchard', $title, $message]),
        };
    }

    private function tool(): string
    {
        return match ($this->os) {
            'Darwin'  => 'osascript',
            'Windows' => 'powershell',
            default   => 'notify-send',
        };
    }
}
