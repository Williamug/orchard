<?php

declare(strict_types=1);

namespace Orchard\Web;

final readonly class Request
{
    /**
     * @param array<string, string> $headers By lowercase name
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $headers = [],
    ) {}

    /**
     * @return self|null Null if this is not HTTP
     */
    public static function parse(string $head): ?self
    {
        $lines = explode("\r\n", $head);

        if (preg_match('~^([A-Z]+) (/[^ ?#]*)(?:\?[^ ]*)? HTTP/1\.[01]$~D', $lines[0], $matches) !== 1) {
            return null;
        }

        $headers = [];

        foreach (array_slice($lines, 1) as $line) {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];

            $headers[strtolower($name)] = trim($value);
        }

        return new self($matches[1], $matches[2], $headers);
    }
}
