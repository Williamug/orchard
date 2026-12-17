# Installation

[Orchard](../README.md) › [Documentation](README.md) › Installation

- [Requirements](#requirements)
- [Linux and macOS](#linux-and-macos)
- [With Composer](#with-composer)
- [PHP in a container](#php-in-a-container)
- [Windows](#windows)
- [Check that it works](#check-that-it-works)
- [Updating Orchard](#updating-orchard)
- [From source](#from-source)

## Requirements

- **PHP 8.2 or newer** with the `mbstring` extension
- **Composer** and **Git**, both available in your `PATH`
- **Linux, macOS or Windows**
- Only for `orchard update --pull-request`: the [GitHub CLI](https://cli.github.com), logged in with `gh auth login`

## Linux and macOS

Orchard is a single file. Download it, make it executable, and move it to a directory in your `PATH`:

```bash
curl -fL -o orchard.phar https://github.com/Williamug/orchard/releases/latest/download/orchard.phar
chmod +x orchard.phar
sudo mv orchard.phar /usr/local/bin/orchard
```

If you have a directory of your own in your `PATH`, such as `~/.local/bin`, you can use that instead. Then you need `sudo` neither now nor for updates.

## With Composer

If Composer's global `vendor/bin` directory is in your `PATH`:

```bash
composer global require williamug/orchard --with-all-dependencies
```

`--with-all-dependencies` lets Composer update packages that Orchard shares with your other global tools, such as the Laravel installer. Without it, Composer stops if one of them is too old.

Update it with `composer global update williamug/orchard`. `orchard self-update` is only for the downloaded file.

## PHP in a container

Some tools, such as [Lerd](https://github.com/lerd-env/lerd), replace the `php` command with one that runs PHP in a container. Orchard then can't start from `/usr/local/bin`, because the container doesn't see that folder: it says that PHP received it through a pipe, and versions before 2.11.1 stop with `unable to open phar for reading`.

Run Orchard with a PHP that is installed on your computer instead. It needs PHP 8.2 or newer with `mbstring`:

```bash
/usr/bin/php --version
/usr/bin/php /usr/local/bin/orchard --version
```

If both work, add this to your `~/.bashrc` or `~/.zshrc`, and open a new terminal:

```bash
alias orchard='TMPDIR="$HOME/.cache" /usr/bin/php /usr/local/bin/orchard'
```

`TMPDIR` is for `orchard update --pull-request`, which works in a temporary copy of each project. Lerd doesn't run PHP in `/tmp`.

Installing Orchard in your home folder, such as with Composer, also lets it start inside the container. But there, your browser may not reach the dashboard of `orchard serve`, and the GitHub CLI may be missing.

## Windows

1. Create a directory for your command-line tools, such as `C:\bin`, and save [orchard.phar](https://github.com/Williamug/orchard/releases/latest/download/orchard.phar) there.
2. In the same directory, create a file named `orchard.bat` with this content:
   ```batch
   @php "%~dp0orchard.phar" %*
   ```
3. Add the directory to your `PATH` environment variable.

Two things differ on Windows: `orchard ui` is not available, and `orchard update` asks its questions as plain text.

## Check that it works

```bash
orchard --version
```

Next, [tell Orchard where your projects are](../README.md#2-tell-orchard-where-your-projects-are).

`orchard` by itself shows a few commands to start with, and `orchard list` shows all of them. In a terminal, a leaf grows above them for a moment, as it does when `orchard serve` starts and after `orchard self-update`. To show it without movement, set the environment variable `ORCHARD_NO_ANIMATION=1`.

## Updating Orchard

```bash
orchard self-update
```

The download is only installed if it matches the SHA-256 checksum published by GitHub. If Orchard is in a system directory such as `/usr/local/bin`, run the command with `sudo`.

On Windows, v1.1.0 cannot replace itself. Download the new version manually once. Later versions can update themselves.

## From source

```bash
git clone https://github.com/Williamug/orchard.git
cd orchard
composer install
php bin/orchard --version
```

`self-update` only works for the downloaded file. From source, use `git pull` and `composer install`.

---

[← Overview](../README.md) · [All documentation](README.md) · [Checking your projects →](checking-projects.md)
