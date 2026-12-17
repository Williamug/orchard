<?php

declare(strict_types=1);

namespace Orchard\Web;

use Orchard\Exception\OrchardException;

/**
 * A minimal web server that only this computer can reach. It never waits for a
 * single connection, so the caller can do other work between polls.
 */
class HttpServer
{
    private const ADDRESS            = '127.0.0.1';
    private const MAX_REQUEST_BYTES  = 16_384;
    private const MAX_CONNECTIONS    = 64;
    private const CONNECTION_SECONDS = 10.0;

    /** @var resource */
    private $socket;

    public readonly int $port;

    /** @var array<int, array{socket: resource, in: string, out: string|null, since: float}> */
    private array $connections = [];

    /**
     * @param int $port Port to listen on, or 0 for any free one
     * @throws OrchardException if the port is not available
     */
    public function __construct(int $port)
    {
        if (PHP_OS_FAMILY === 'Windows' && $port !== 0 && $this->isAnswering($port)) {
            throw OrchardException::serverFailed($port, 'it is already in use');
        }

        $socket = @stream_socket_server(sprintf('tcp://%s:%d', self::ADDRESS, $port), $code, $error);

        if ($socket === false) {
            throw OrchardException::serverFailed($port, $error);
        }

        stream_set_blocking($socket, false);

        $this->socket = $socket;
        $this->port   = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    }

    /**
     * Handle what can be handled now, waiting no longer than $seconds for something to happen.
     *
     * @param callable(Request): Response $handler
     */
    public function poll(callable $handler, float $seconds): void
    {
        $read  = count($this->connections) < self::MAX_CONNECTIONS ? [-1 => $this->socket] : [];
        $write = [];
        $other = null;

        foreach ($this->connections as $id => $connection) {
            if ($connection['out'] === null) {
                $read[$id] = $connection['socket'];
            } else {
                $write[$id] = $connection['socket'];
            }
        }

        // Fails when a signal arrives, which is no reason to stop
        if (@stream_select($read, $write, $other, (int) $seconds, (int) (fmod($seconds, 1) * 1_000_000))) {
            if (isset($read[-1])) {
                $this->accept();
                unset($read[-1]);
            }

            array_map(fn (int $id) => $this->read($id, $handler), array_keys($read));
            array_map($this->write(...), array_keys($write));
        }

        foreach ($this->connections as $id => $connection) {
            if (microtime(true) - $connection['since'] > self::CONNECTION_SECONDS) {
                $this->close($id);
            }
        }
    }

    /**
     * Stop listening, so that the port is free again.
     */
    public function stop(): void
    {
        array_map($this->close(...), array_keys($this->connections));
        fclose($this->socket);
    }

    /**
     * Windows lets several programs listen on the same port, so listening doesn't fail there.
     */
    private function isAnswering(int $port): bool
    {
        $connection = @stream_socket_client(sprintf('tcp://%s:%d', self::ADDRESS, $port), timeout: 0.5);

        return $connection !== false;
    }

    private function accept(): void
    {
        $socket = @stream_socket_accept($this->socket, 0);

        if ($socket !== false) {
            stream_set_blocking($socket, false);
            $this->connections[(int) $socket] = ['socket' => $socket, 'in' => '', 'out' => null, 'since' => microtime(true)];
        }
    }

    /**
     * @param callable(Request): Response $handler
     */
    private function read(int $id, callable $handler): void
    {
        $connection = &$this->connections[$id];
        $data       = @fread($connection['socket'], 8192);

        if ($data === false || $data === '') {
            $this->close($id);
            return;
        }

        $connection['in'] .= $data;
        $end               = strpos($connection['in'], "\r\n\r\n");

        if ($end === false) {
            if (strlen($connection['in']) > self::MAX_REQUEST_BYTES) {
                $this->close($id);
            }

            return;
        }

        $request  = Request::parse(substr($connection['in'], 0, $end));
        $response = match (true) {
            $request === null                 => new Response(400, 'Bad request'),
            !$this->isAddressedToUs($request) => new Response(403, 'Wrong host'),
            default                           => $handler($request),
        };

        $connection['out'] = $response->toHttp();
        $this->write($id);
    }

    private function write(int $id): void
    {
        $connection = &$this->connections[$id];
        $written    = @fwrite($connection['socket'], (string) $connection['out']);

        if ($written === false) {
            $this->close($id);
            return;
        }

        $connection['out'] = substr((string) $connection['out'], $written);

        if ($connection['out'] === '') {
            $this->close($id);
        }
    }

    private function close(int $id): void
    {
        fclose($this->connections[$id]['socket']);
        unset($this->connections[$id]);
    }

    /**
     * Another website can point its own domain name at this computer, and would then be
     * allowed to read the answers. Its name in the Host header gives it away.
     */
    private function isAddressedToUs(Request $request): bool
    {
        return in_array(
            $request->headers['host'] ?? '',
            [sprintf('%s:%d', self::ADDRESS, $this->port), sprintf('localhost:%d', $this->port)],
            true,
        );
    }
}
