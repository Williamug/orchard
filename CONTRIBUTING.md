# Contributing

Orchard is a PHP command-line application built on Symfony Console.

```bash
git clone https://github.com/Williamug/orchard.git
cd orchard
composer install
php bin/orchard --version
```

## Tests

```bash
./vendor/bin/phpunit
```

They use real git repositories and processes in temporary directories. Composer and the GitHub CLI are replaced by scripts, so nothing is downloaded or published. Tests that need a Unix shell are skipped on Windows.

GitHub Actions runs them on Linux and Windows with all supported PHP versions.

## Where things are

| Directory | Contents |
| :--- | :--- |
| `src/Command` | One class per command |
| `src/Service` | Finding projects, running Composer and git, updating |
| `src/Ui` | The terminal UI |
| `src/Web` | The browser dashboard and its small web server |
| `src/DTO` | Data passed between them |

## Building

`composer build` creates `dist/orchard.phar`.

## Releasing

1. Run `composer support-data` to refresh the Laravel and PHP support dates in `src/Resources/support.json`.
2. Set `VERSION` in `src/Application.php` and merge it into `main`.
3. Tag that commit with the same version and push the tag, for example `git tag v1.2.0 && git push origin v1.2.0`.

GitHub Actions then runs the tests, builds the PHAR and publishes the release. It stops if the PHAR's version does not match the tag. Create only the tag, not the release itself.
