<?php

declare(strict_types=1);

namespace Orchard\Web;

final readonly class Response
{
    private const REASONS = [
        200 => 'OK', 202 => 'Accepted', 400 => 'Bad Request', 403 => 'Forbidden',
        404 => 'Not Found', 405 => 'Method Not Allowed',
    ];

    public function __construct(
        public int $status,
        public string $body,
        public string $type = 'text/plain; charset=utf-8',
    ) {}

    public function toHttp(): string
    {
        return implode("\r\n", [
            sprintf('HTTP/1.1 %d %s', $this->status, self::REASONS[$this->status]),
            'Content-Type: ' . $this->type,
            'Content-Length: ' . strlen($this->body),
            'Connection: close',
            'Cache-Control: no-store',
            // The page loads nothing from elsewhere, and no other page can embed it
            "Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; connect-src 'self'; "
                . "base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
            'X-Content-Type-Options: nosniff',
            'Referrer-Policy: no-referrer',
            'Cross-Origin-Resource-Policy: same-origin',
            '',
            $this->body,
        ]);
    }
}
