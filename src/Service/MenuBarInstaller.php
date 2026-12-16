<?php

declare(strict_types=1);

namespace Orchard\Service;

use Orchard\Exception\OrchardException;
use Symfony\Component\Process\Process;

/**
 * Installs the menu bar app from its latest release on GitHub, and removes it.
 *
 * Downloaded by Orchard rather than by a browser, the app is not marked as coming from the internet, so macOS and
 * Windows don't warn about it being unsigned.
 */
class MenuBarInstaller
{
    public const REPOSITORY = 'Williamug/orchard-desktop';

    private const LATEST_RELEASE_URL = 'https://api.github.com/repos/' . self::REPOSITORY . '/releases/latest';
    private const USER_AGENT         = 'Orchard-CLI';
    private const BUNDLE_ID          = 'io.github.williamug.orchard-desktop';
    // The app's executable inside Orchard.app, and as installed on Linux
    private const MAC_PROCESS        = 'orchard-desktop';
    private const LINUX_FILE         = 'orchard-menubar.AppImage';

    private const ASSETS = [
        'Darwin'  => 'Orchard-macos.dmg',
        'Linux'   => 'Orchard-linux.AppImage',
        'Windows' => 'Orchard-windows-setup.exe',
    ];

    /** @var \Closure(list<string>): array{int, string} Runs a command, returns its exit code and output */
    private readonly \Closure $run;

    /** @var \Closure(string): array<string, mixed> */
    private readonly \Closure $fetchJson;

    /** @var \Closure(string, string): void Saves a URL to a file */
    private readonly \Closure $download;

    public function __construct(
        private readonly string $home,
        private readonly string $os = PHP_OS_FAMILY,
        ?\Closure $run = null,
        ?\Closure $fetchJson = null,
        ?\Closure $download = null,
        private readonly ?string $applications = null,
        private readonly ?string $tmp = null,
    ) {
        $this->run = $run ?? static function (array $command): array {
            // An installer waits for its user, so there is no time limit
            $process = new Process($command, null, null, null, null);
            $process->run();

            return [(int) $process->getExitCode(), trim($process->getOutput() . "\n" . $process->getErrorOutput())];
        };
        $this->fetchJson = $fetchJson ?? function (string $url): array {
            $stream = $this->open($url, 'Accept: application/vnd.github+json');
            $data   = json_decode((string) stream_get_contents($stream), true);
            fclose($stream);

            return is_array($data) ? $data : [];
        };
        $this->download = $download ?? function (string $url, string $target): void {
            $stream = $this->open($url);
            $copied = @file_put_contents($target, $stream);
            fclose($stream);

            if ($copied === false) {
                throw OrchardException::menuBarFailed(sprintf('could not write %s', $target));
            }
        };
    }

    public function isSupported(): bool
    {
        return isset(self::ASSETS[$this->os]);
    }

    /**
     * The latest release's version, and the address and checksum of the file for this system.
     *
     * @return array{version: string, url: string, sha256: string}
     */
    public function latest(): array
    {
        $asset   = $this->asset();
        $data    = ($this->fetchJson)(self::LATEST_RELEASE_URL);
        $version = ltrim((string) ($data['tag_name'] ?? ''), 'v');

        if ($version === '') {
            throw OrchardException::menuBarFailed('GitHub returned no release. See https://github.com/' . self::REPOSITORY . '/releases');
        }

        foreach (is_array($data['assets'] ?? null) ? $data['assets'] : [] as $file) {
            if (($file['name'] ?? null) !== $asset) {
                continue;
            }

            if (preg_match('/^sha256:([0-9a-f]{64})$/', (string) ($file['digest'] ?? ''), $matches) !== 1) {
                throw OrchardException::menuBarFailed(sprintf('release %s has no checksum to verify %s with', $version, $asset));
            }

            return ['version' => $version, 'url' => (string) $file['browser_download_url'], 'sha256' => $matches[1]];
        }

        throw OrchardException::menuBarFailed(sprintf('release %s has no %s', $version, $asset));
    }

    /**
     * Download, verify and install a release, replacing an earlier one. Returns where it is.
     *
     * @param array{version: string, url: string, sha256: string} $release From latest()
     */
    public function install(array $release, bool $start = true): string
    {
        $directory = ($this->tmp ?? sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'orchard-menubar-' . bin2hex(random_bytes(4));
        $file      = $directory . DIRECTORY_SEPARATOR . $this->asset();

        if (!@mkdir($directory, 0700, true)) {
            throw OrchardException::menuBarFailed(sprintf('could not create %s', $directory));
        }

        try {
            ($this->download)($release['url'], $file);

            if (!is_file($file) || !hash_equals($release['sha256'], (string) hash_file('sha256', $file))) {
                throw OrchardException::menuBarFailed('the download does not match its published checksum');
            }

            $where = match ($this->os) {
                'Darwin'  => $this->installMac($file, $directory, $start),
                'Linux'   => $this->installLinux($file, $start),
                default   => $this->installWindows($file),
            };

            if ($this->os !== 'Darwin') {
                @mkdir(dirname($this->versionFile()), 0700, true);
                @file_put_contents($this->versionFile(), $release['version'] . "\n");
            }

            return $where;
        } finally {
            $this->removeDirectory($directory);
        }
    }

    /**
     * Remove the app, and its start at login. Returns what was removed.
     *
     * @return list<string>
     */
    public function remove(): array
    {
        if ($this->os === 'Windows') {
            throw OrchardException::menuBarFailed('on Windows, remove Orchard in Settings › Apps › Installed apps');
        }

        $removed = [];

        if ($this->os === 'Darwin') {
            $app = $this->macApp();

            if (is_dir($app)) {
                $this->assertOurApp($app);
                ($this->run)(['pkill', '-x', self::MAC_PROCESS]);
                $this->mustRun(['rm', '-rf', $app]);
                $removed[] = $app;
            }

            // Written by the app's "Start at login"
            $files = [$this->home . '/Library/LaunchAgents/Orchard.plist'];
        } else {
            ($this->run)(['pkill', '-f', self::LINUX_FILE]);
            $files = [
                $this->versionFile(),
                $this->linuxApp(),
                $this->home . '/.local/share/applications/orchard-menubar.desktop',
                $this->home . '/.config/autostart/Orchard.desktop',
            ];
        }

        foreach ($files as $file) {
            if (is_file($file) && @unlink($file)) {
                $removed[] = $file;
            }
        }

        return $removed;
    }

    /**
     * The installed app's version, or null if it isn't installed or its version is unknown.
     */
    public function installedVersion(): ?string
    {
        if ($this->os === 'Darwin') {
            $plist = (string) @file_get_contents($this->macApp() . '/Contents/Info.plist');

            return preg_match('~<key>CFBundleShortVersionString</key>\s*<string>([^<]+)</string>~', $plist, $matches) === 1 ? $matches[1] : null;
        }

        // An AppImage or a Windows installation doesn't say, so install() notes it
        $version = trim((string) @file_get_contents($this->versionFile()));

        return $version !== '' && ($this->os === 'Windows' || is_file($this->linuxApp())) ? $version : null;
    }

    /**
     * Where the app is installed, or null if it isn't.
     */
    public function installed(): ?string
    {
        return match ($this->os) {
            'Darwin' => is_dir($this->macApp()) ? $this->macApp() : null,
            'Linux'  => is_file($this->linuxApp()) ? $this->linuxApp() : null,
            default  => null,
        };
    }

    private function asset(): string
    {
        return self::ASSETS[$this->os] ?? throw OrchardException::menuBarFailed(sprintf('there is no menu bar app for %s', $this->os));
    }

    private function macApp(): string
    {
        // Without permission for /Applications, as for a standard user, in the home folder's own
        $folder = $this->applications ?? (is_writable('/Applications') ? '/Applications' : $this->home . '/Applications');

        return $folder . '/Orchard.app';
    }

    private function versionFile(): string
    {
        return $this->home . '/.orchard/menubar-version';
    }

    private function linuxApp(): string
    {
        return $this->home . '/.local/bin/' . self::LINUX_FILE;
    }

    private function installMac(string $dmg, string $directory, bool $start): string
    {
        $app    = $this->macApp();
        $volume = $directory . '/volume';

        if (is_dir($app)) {
            $this->assertOurApp($app);
        }

        $this->mustRun(['hdiutil', 'attach', '-nobrowse', '-readonly', '-noautoopen', '-mountpoint', $volume, $dmg]);

        try {
            if (!is_dir(dirname($app)) && !@mkdir(dirname($app), 0755, true)) {
                throw OrchardException::menuBarFailed(sprintf('could not create %s', dirname($app)));
            }

            // Quit the running app, which is replaced
            ($this->run)(['pkill', '-x', self::MAC_PROCESS]);
            $this->mustRun(['rm', '-rf', $app]);
            $this->mustRun(['ditto', $volume . '/Orchard.app', $app]);
        } finally {
            ($this->run)(['hdiutil', 'detach', $volume, '-quiet']);
        }

        $this->moveLoginItem($app . '/Contents/MacOS/' . self::MAC_PROCESS);

        if ($start) {
            ($this->run)(['open', $app]);
        }

        return $app;
    }

    /**
     * "Start at login" names the app's executable. Installed somewhere else before, such as a build of its own,
     * it would start the old one.
     */
    private function moveLoginItem(string $executable): void
    {
        $file  = $this->home . '/Library/LaunchAgents/Orchard.plist';
        $plist = is_file($file) ? (string) file_get_contents($file) : '';
        $moved = preg_replace(
            '~<string>[^<]*/Orchard\.app/Contents/MacOS/' . self::MAC_PROCESS . '</string>~',
            '<string>' . htmlspecialchars($executable, ENT_XML1) . '</string>',
            $plist,
        );

        if ($moved !== null && $moved !== $plist) {
            file_put_contents($file, $moved);
        }
    }

    private function installLinux(string $appImage, bool $start): string
    {
        $app     = $this->linuxApp();
        $entries = $this->home . '/.local/share/applications';

        foreach ([dirname($app), $entries] as $folder) {
            if (!is_dir($folder) && !@mkdir($folder, 0755, true)) {
                throw OrchardException::menuBarFailed(sprintf('could not create %s', $folder));
            }
        }

        ($this->run)(['pkill', '-f', self::LINUX_FILE]);

        if (!@copy($appImage, $app) || !@chmod($app, 0755)) {
            throw OrchardException::menuBarFailed(sprintf('could not write %s', $app));
        }

        // So that it can be found in the desktop's menu
        file_put_contents($entries . '/orchard-menubar.desktop', implode("\n", [
            '[Desktop Entry]',
            'Type=Application',
            'Name=Orchard',
            'Comment=See which Laravel projects need attention',
            'Exec="' . $app . '"',
            'Categories=Development;',
            'Terminal=false',
            '',
        ]));

        if ($start) {
            ($this->run)(['sh', '-c', 'nohup "$0" >/dev/null 2>&1 &', $app]);
        }

        return $app;
    }

    private function installWindows(string $installer): string
    {
        // The installer asks where to install, and can start the app when it's done
        [$code, $output] = ($this->run)([$installer]);

        if ($code !== 0) {
            throw OrchardException::menuBarFailed(sprintf('the installer stopped%s', $output !== '' ? ': ' . $output : ''));
        }

        return 'Orchard, in the Start menu';
    }

    /**
     * Never replace or remove another app that happens to be called Orchard.
     */
    private function assertOurApp(string $app): void
    {
        $plist = (string) @file_get_contents($app . '/Contents/Info.plist');

        if (!str_contains($plist, '<string>' . self::BUNDLE_ID . '</string>')) {
            throw OrchardException::menuBarFailed(sprintf('%s is another app, so it was left alone', $app));
        }
    }

    /**
     * @param list<string> $command
     */
    private function mustRun(array $command): void
    {
        [$code, $output] = ($this->run)($command);

        if ($code !== 0) {
            throw OrchardException::menuBarFailed(sprintf('%s failed%s', $command[0], $output !== '' ? ': ' . $output : ''));
        }
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            // The mounted volume is detached by now, and must not be followed if it isn't
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($directory);
    }

    /**
     * @return resource
     */
    private function open(string $url, string ...$headers)
    {
        $context = stream_context_create(['http' => ['header' => ['User-Agent: ' . self::USER_AGENT, ...$headers]]]);
        $stream  = @fopen($url, 'rb', false, $context);

        if ($stream === false) {
            throw OrchardException::menuBarFailed(error_get_last()['message'] ?? sprintf('could not open %s', $url));
        }

        return $stream;
    }
}
