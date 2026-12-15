<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\Exception\OrchardException;
use Symfony\Component\Process\Process;

/**
 * Runs a command every day, with the scheduler each system has: launchd on macOS, cron on Linux and the
 * Task Scheduler on Windows.
 *
 * Jobs started by a scheduler get a bare environment, so the PATH that finds Composer, Git and npm is saved
 * with the job, together with what Linux needs to show notifications.
 */
class Scheduler
{
    public const LABEL = 'io.github.williamug.orchard';

    // Marks the line in a crontab
    private const CRON_MARK = '# orchard check';

    private const WINDOWS_TASK = 'Orchard check';

    // Carried into the job, so that it finds the same programs and can show notifications
    private const ENVIRONMENT = ['PATH', 'HOME', 'COMPOSER_HOME', 'DISPLAY', 'WAYLAND_DISPLAY', 'DBUS_SESSION_BUS_ADDRESS', 'XDG_RUNTIME_DIR'];

    /** @var \Closure(list<string>, ?string): array{int, string} */
    private readonly \Closure $run;

    /**
     * @param (\Closure(list<string>, ?string): array{int, string})|null $run Runs a command with optional input, returns its exit code and output
     * @param array<string, string>|null $environment
     */
    public function __construct(
        private readonly string $home,
        private readonly string $os = PHP_OS_FAMILY,
        ?\Closure $run = null,
        private readonly ?array $environment = null,
    ) {
        $this->run = $run ?? static function (array $command, ?string $input): array {
            $process = new Process($command, null, null, $input, 60);
            $process->run();

            return [(int) $process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
        };
    }

    /**
     * Whether a check missed while the computer slept runs when it wakes.
     */
    public function catchesUp(): bool
    {
        return $this->os === 'Darwin';
    }

    public function logFile(): string
    {
        return $this->home . '/.orchard/check.log';
    }

    /**
     * Replaces an earlier job.
     *
     * @param list<string> $command
     * @return string Where the job is kept
     * @throws OrchardException
     */
    public function install(array $command, int $hour, int $minute): string
    {
        return match ($this->os) {
            'Darwin'  => $this->installLaunchAgent($command, $hour, $minute),
            'Windows' => $this->installTask($command, $hour, $minute),
            default   => $this->installCron($command, $hour, $minute),
        };
    }

    /**
     * @return bool Whether there was a job to remove
     * @throws OrchardException
     */
    public function remove(): bool
    {
        switch ($this->os) {
            case 'Darwin':
                if (!is_file($this->plistPath())) {
                    return false;
                }

                ($this->run)(['launchctl', 'bootout', $this->domain() . '/' . self::LABEL], null);
                unlink($this->plistPath());

                return true;

            case 'Windows':
                [$code] = ($this->run)(['schtasks', '/Delete', '/F', '/TN', self::WINDOWS_TASK], null);

                return $code === 0;

            default:
                $lines = $this->crontab();
                $kept  = array_values(array_filter($lines, static fn (string $line) => !str_ends_with($line, self::CRON_MARK)));

                if ($kept === $lines) {
                    return false;
                }

                $this->writeCrontab($kept);

                return true;
        }
    }

    /**
     * Where the job is kept, or null if there is none.
     */
    public function installed(): ?string
    {
        return match ($this->os) {
            'Darwin'  => is_file($this->plistPath()) ? $this->plistPath() : null,
            'Windows' => ($this->run)(['schtasks', '/Query', '/TN', self::WINDOWS_TASK], null)[0] === 0 ? 'Task Scheduler: ' . self::WINDOWS_TASK : null,
            default   => array_filter($this->crontab(), static fn (string $line) => str_ends_with($line, self::CRON_MARK)) !== [] ? 'your crontab' : null,
        };
    }

    /**
     * @param list<string> $command
     */
    public function plist(array $command, int $hour, int $minute): string
    {
        $string = static fn (string $value) => '<string>' . htmlspecialchars($value, ENT_XML1) . '</string>';

        $arguments   = implode("\n        ", array_map($string, $command));
        $environment = implode("\n        ", array_map(
            static fn (string $name, string $value) => '<key>' . htmlspecialchars($name, ENT_XML1) . "</key>\n        " . $string($value),
            array_keys($this->environment()),
            $this->environment(),
        ));
        $log = $string($this->logFile());

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
            <plist version="1.0">
            <dict>
                <key>Label</key>
                <string>{$this->label()}</string>
                <key>ProgramArguments</key>
                <array>
                    $arguments
                </array>
                <key>EnvironmentVariables</key>
                <dict>
                    $environment
                </dict>
                <key>StartCalendarInterval</key>
                <dict>
                    <key>Hour</key>
                    <integer>$hour</integer>
                    <key>Minute</key>
                    <integer>$minute</integer>
                </dict>
                <key>StandardOutPath</key>
                $log
                <key>StandardErrorPath</key>
                $log
            </dict>
            </plist>

            XML;
    }

    /**
     * @param list<string> $command
     */
    public function cronLine(array $command, int $hour, int $minute): string
    {
        $variables = implode(' ', array_map(
            static fn (string $name, string $value) => $name . '=' . escapeshellarg($value),
            array_keys($this->environment()),
            $this->environment(),
        ));

        return sprintf(
            '%d %d * * * %s %s >> %s 2>&1 %s',
            $minute,
            $hour,
            $variables,
            implode(' ', array_map('escapeshellarg', $command)),
            escapeshellarg($this->logFile()),
            self::CRON_MARK,
        );
    }

    /**
     * @param list<string> $command
     */
    private function installLaunchAgent(array $command, int $hour, int $minute): string
    {
        $this->makeDirectory(dirname($this->plistPath()));
        $this->makeDirectory(dirname($this->logFile()));

        // Unloaded first, or launchd keeps the old schedule
        ($this->run)(['launchctl', 'bootout', $this->domain() . '/' . self::LABEL], null);
        file_put_contents($this->plistPath(), $this->plist($command, $hour, $minute));

        [$code, $output] = ($this->run)(['launchctl', 'bootstrap', $this->domain(), $this->plistPath()], null);

        if ($code !== 0) {
            throw OrchardException::scheduleFailed(trim($output));
        }

        return $this->plistPath();
    }

    /**
     * @param list<string> $command
     */
    private function installCron(array $command, int $hour, int $minute): string
    {
        $this->makeDirectory(dirname($this->logFile()));

        $lines   = array_values(array_filter($this->crontab(), static fn (string $line) => !str_ends_with($line, self::CRON_MARK)));
        $lines[] = $this->cronLine($command, $hour, $minute);
        $this->writeCrontab($lines);

        return 'your crontab';
    }

    /**
     * @param list<string> $command
     */
    private function installTask(array $command, int $hour, int $minute): string
    {
        $line = implode(' ', array_map(static fn (string $part) => '"' . $part . '"', $command));

        [$code, $output] = ($this->run)([
            'schtasks', '/Create', '/F', '/SC', 'DAILY', '/TN', self::WINDOWS_TASK,
            '/ST', sprintf('%02d:%02d', $hour, $minute), '/TR', $line,
        ], null);

        if ($code !== 0) {
            throw OrchardException::scheduleFailed(trim($output));
        }

        return 'Task Scheduler: ' . self::WINDOWS_TASK;
    }

    /**
     * @return list<string>
     */
    private function crontab(): array
    {
        // Exits with 1 when the user has no crontab yet
        [$code, $output] = ($this->run)(['crontab', '-l'], null);

        return $code === 0 ? array_values(array_filter(explode("\n", $output), static fn (string $line) => trim($line) !== '')) : [];
    }

    /**
     * @param list<string> $lines
     */
    private function writeCrontab(array $lines): void
    {
        [$code, $output] = ($this->run)(['crontab', '-'], $lines === [] ? '' : implode("\n", $lines) . "\n");

        if ($code !== 0) {
            throw OrchardException::scheduleFailed(trim($output));
        }
    }

    /**
     * @return array<string, string>
     */
    private function environment(): array
    {
        $values = [];

        foreach (self::ENVIRONMENT as $name) {
            $value = $this->environment !== null ? ($this->environment[$name] ?? null) : (getenv($name) ?: null);

            if ($value !== null && $value !== '') {
                $values[$name] = $value;
            }
        }

        return $values;
    }

    private function plistPath(): string
    {
        return $this->home . '/Library/LaunchAgents/' . self::LABEL . '.plist';
    }

    private function label(): string
    {
        return self::LABEL;
    }

    private function domain(): string
    {
        return 'gui/' . (function_exists('posix_getuid') ? posix_getuid() : (int) trim(($this->run)(['id', '-u'], null)[1]));
    }

    private function makeDirectory(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw OrchardException::scheduleFailed(sprintf('Could not create %s', $directory));
        }
    }
}
