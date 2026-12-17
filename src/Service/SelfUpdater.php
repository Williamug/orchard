<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\DTO\Release;
use Orchard\Exception\OrchardException;

class SelfUpdater
{
    private const LATEST_RELEASE_URL = 'https://api.github.com/repos/Williamug/orchard/releases/latest';
    private const USER_AGENT         = 'Orchard-CLI-Updater';

    /**
     * @throws OrchardException
     */
    public function latestRelease(): Release
    {
        $stream = $this->open(self::LATEST_RELEASE_URL, 'Accept: application/vnd.github+json');
        $data   = json_decode((string) stream_get_contents($stream), true);
        fclose($stream);

        return Release::fromGitHub(is_array($data) ? $data : []);
    }

    /**
     * Download a release and replace $target with it, once the checksum matches.
     *
     * @throws OrchardException if anything goes wrong, leaving $target untouched
     */
    public function install(Release $release, string $target): void
    {
        // Same directory as the target, so that renaming it is atomic
        $temporary = $target . '.tmp';

        if (!is_writable(dirname($target))) {
            throw OrchardException::updateFailed(sprintf('no permission to write to %s', dirname($target)));
        }

        try {
            $stream = $this->open($release->downloadUrl);
            $copied = @file_put_contents($temporary, $stream);
            fclose($stream);

            if ($copied === false) {
                throw OrchardException::updateFailed(sprintf('could not write %s', $temporary));
            }

            if (!hash_equals($release->sha256, (string) hash_file('sha256', $temporary))) {
                throw OrchardException::updateFailed('the download does not match its published checksum');
            }

            if (!$this->replace($target, $temporary)) {
                throw OrchardException::updateFailed(sprintf('could not replace %s', $target));
            }
        } finally {
            if (file_exists($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function replace(string $target, string $replacement): bool
    {
        // Windows does not allow renaming over a running PHAR, only overwriting it
        if (PHP_OS_FAMILY === 'Windows') {
            return @copy($replacement, $target)
                && hash_file('sha256', $target) === hash_file('sha256', $replacement);
        }

        return @chmod($replacement, fileperms($target)) && @rename($replacement, $target);
    }

    /**
     * @return resource
     */
    private function open(string $url, string ...$headers)
    {
        $context = stream_context_create(['http' => [
            'header' => ['User-Agent: ' . self::USER_AGENT, ...$headers],
            // Keeps the response, which says why GitHub refused
            'ignore_errors' => true,
        ]]);

        $stream = @fopen($url, 'rb', false, $context);

        if ($stream === false) {
            throw OrchardException::updateFailed(error_get_last()['message'] ?? sprintf('could not open %s', $url));
        }

        $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        $problem = self::problem(is_array($headers) ? $headers : [], time());

        if ($problem !== null) {
            fclose($stream);
            throw OrchardException::updateFailed($problem);
        }

        return $stream;
    }

    /**
     * What went wrong according to a response, or null if it succeeded.
     *
     * @param array<mixed> $headers Response headers, including those of redirects before it
     */
    public static function problem(array $headers, int $now): ?string
    {
        $status = null;
        $values = [];

        foreach ($headers as $header) {
            if (preg_match('~^HTTP/\S+ (\d{3})~', (string) $header, $match) === 1) {
                $status = (int) $match[1];
                $values = [];
            } elseif (str_contains((string) $header, ':')) {
                [$name, $value] = explode(':', (string) $header, 2);
                $values[strtolower(trim($name))] = trim($value);
            }
        }

        if ($status === null || $status < 400) {
            return null;
        }

        if (!in_array($status, [403, 429], true) || ($values['x-ratelimit-remaining'] ?? null) !== '0') {
            return sprintf('GitHub answered with HTTP status %d', $status);
        }

        $minutes = max(1, (int) ceil(((int) ($values['x-ratelimit-reset'] ?? 0) - $now) / 60));

        return sprintf(
            'GitHub only answers a limited number of requests per hour from one internet connection, and that number is reached. Try again in %d minute%s',
            $minutes,
            $minutes === 1 ? '' : 's',
        );
    }
}
