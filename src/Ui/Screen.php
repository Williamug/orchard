<?php

declare(strict_types=1);

namespace Orchard\Ui;

use Symfony\Component\Console\Output\OutputInterface;

/**
 * Full-screen access to the terminal. What was on it returns after close().
 */
class Screen
{
    private const RESIZE_CHECK_SECONDS = 1.0;

    private ?string $savedMode = null;

    /** @var list<string> */
    private array $shown = [];

    /** @var array{int, int} */
    private array $size = [80, 24];

    private float $sizeCheckedAt = 0.0;

    public function __construct(
        private readonly OutputInterface $output,
    ) {}

    public function open(): void
    {
        $this->savedMode = trim((string) shell_exec('stty -g'));

        // Ctrl+C arrives as a key, so that a running update is not stopped by accident
        shell_exec('stty -icanon -isig -echo');
        $this->write("\e[?1049h\e[?25l\e[2J");

        // Covers fatal errors, after which no other code runs
        register_shutdown_function($this->close(...));

        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);

            foreach ([SIGTERM, SIGHUP] as $signal) {
                pcntl_signal($signal, static fn () => exit(128 + $signal));
            }
        }
    }

    public function close(): void
    {
        if ($this->savedMode === null) {
            return;
        }

        $this->write("\e[?25h\e[?1049l");
        shell_exec('stty ' . escapeshellarg($this->savedMode));
        $this->savedMode = null;
    }

    /**
     * Wait for key presses, but no longer than $seconds.
     *
     * @return list<string> See Key
     */
    public function readKeys(float $seconds): array
    {
        $read  = [STDIN];
        $other = null;

        // Fails when a signal arrives, which is no reason to stop
        if (!@stream_select($read, $other, $other, 0, (int) ($seconds * 1_000_000))) {
            return [];
        }

        $input = fread(STDIN, 1024);

        return $input === false || $input === '' ? [Key::CLOSED] : Key::parse($input);
    }

    /**
     * @return array{int, int} Columns and rows
     */
    public function size(): array
    {
        if (microtime(true) - $this->sizeCheckedAt >= self::RESIZE_CHECK_SECONDS) {
            $this->sizeCheckedAt = microtime(true);

            if (
                preg_match('~^(\d+) (\d+)~', (string) shell_exec('stty size'), $matches) === 1
                && $this->size !== [(int) $matches[2], (int) $matches[1]]
                && (int) $matches[1] > 0
            ) {
                $this->size  = [(int) $matches[2], (int) $matches[1]];
                $this->shown = [];
                $this->write("\e[2J");
            }
        }

        return $this->size;
    }

    /**
     * Show these lines from the top. Only the ones that changed are sent.
     *
     * @param list<string> $lines With formatting tags
     */
    public function draw(array $lines): void
    {
        $changes = '';

        for ($row = 0, $rows = max(count($lines), count($this->shown)); $row < $rows; $row++) {
            $line = $lines[$row] ?? '';

            if ($line !== ($this->shown[$row] ?? null)) {
                $changes .= sprintf("\e[%d;1H\e[0m%s\e[K", $row + 1, $this->output->getFormatter()->format($line));
            }
        }

        if ($changes !== '') {
            $this->write($changes);
        }

        $this->shown = $lines;
    }

    private function write(string $data): void
    {
        $this->output->write($data, false, OutputInterface::OUTPUT_RAW);
    }
}
