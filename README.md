# 🍃 Orchard

[![Tests](https://github.com/Williamug/orchard/actions/workflows/test.yml/badge.svg)](https://github.com/Williamug/orchard/actions/workflows/test.yml)
[![Latest release](https://img.shields.io/github/v/release/Williamug/orchard)](https://github.com/Williamug/orchard/releases/latest)
[![Downloads](https://img.shields.io/github/downloads/Williamug/orchard/total?label=downloads)](https://github.com/Williamug/orchard/releases)
[![Packagist downloads](https://img.shields.io/packagist/dt/williamug/orchard?label=packagist)](https://packagist.org/packages/williamug/orchard)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

**Keep all your Laravel projects up to date and secure, from one place.**

If you look after more than a few Laravel projects, you know the routine: open each one, check what is outdated, look for vulnerabilities, run `composer update`, run the tests, commit, and move on to the next. It takes hours, so it gets postponed, and old packages with known security holes stay in production.

Orchard does this for all your projects at once:

- **See where you stand.** Which projects are outdated, and which have known vulnerabilities?
- **Update them together.** All packages, a single one, or only the vulnerable ones.
- **Know what broke.** Run each project's tests after its update.
- **Stay in control.** Your unfinished work is never touched, and nothing is committed or pushed unless you ask for it.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/dashboard-dark.png">
  <img src="docs/images/dashboard-light.png" alt="The Orchard dashboard: a table of example projects with their Laravel version, git state, outdated packages and vulnerabilities">
</picture>

Orchard is a command-line tool. It needs nothing installed in your projects, and runs on Linux, macOS and Windows.

## Quick start

### 1. Install

You need PHP 8.2 or newer with the `mbstring` extension, Composer and Git.

```bash
curl -fL -o orchard.phar https://github.com/Williamug/orchard/releases/latest/download/orchard.phar
chmod +x orchard.phar
sudo mv orchard.phar /usr/local/bin/orchard
```

On Windows, or to install from source, see [Installation](docs/installation.md).

### 2. Tell Orchard where your projects are

Create a file named `.orchard.json` in your home directory, with the folder that contains your projects:

```json
{
  "base_path": "~/sites"
}
```

Check that Orchard finds them:

```bash
orchard scan
```

### 3. See how they are doing

```bash
orchard serve
```

Open the address it prints to see all your projects in your browser. This only looks and changes nothing. If you prefer the terminal, use `orchard ui`.

### 4. Update

```bash
orchard update
```

Orchard lets you choose the projects, shows what it is about to do, and waits for you to confirm.

Not ready yet? `orchard update --dry-run` shows what would happen without changing anything.

## What do you want to do?

| I want to… | Command |
| :--- | :--- |
| See all projects in my browser | `orchard serve` |
| See and update projects on one screen in the terminal | `orchard ui` |
| List known vulnerabilities, in Composer and npm packages | `orchard audit` |
| Find Laravel and PHP versions that no longer get security fixes | `orchard status` |
| List outdated packages | `orchard outdated` |
| Choose projects and update them | `orchard update` |
| Fix only known vulnerabilities | `orchard update --security` |
| Update npm packages too, or only them | `orchard update --npm`, `orchard update --only=npm` |
| Update one package everywhere | `orchard update --package=laravel/framework` |
| Run the tests after each update | `orchard update --check="php artisan test"` |
| Get a pull request for each project, even while I'm in the middle of something | `orchard update --pull-request` |
| Send those pull requests to another branch, such as `develop` | `orchard update --pull-request --base=develop` |
| Update everything without questions | `orchard update --no-interaction` |
| Update Orchard itself | `orchard self-update` |

The options can be combined. This fixes vulnerabilities, runs the tests, and opens pull requests for the projects that pass:

```bash
orchard update --security --check="php artisan test" --pull-request
```

## What Orchard will never do

1. **Touch uncommitted work.** A project with uncommitted changes is skipped. With `--pull-request`, the update happens in a separate copy instead, so your folder stays exactly as it is.
2. **Change your version constraints.** Orchard runs `composer update`, within the limits of your `composer.json`.
3. **Commit or push without being asked.** That takes `--commit` or `--pull-request`. Even then, Orchard never force-pushes, never merges, and never pushes to the branch you were on.
4. **Let one failure stop the rest.** If a project fails, it is left as it is for you to look at, and Orchard continues with the others.

> `composer update` runs the scripts and plugins of each project with your permissions. Only update projects you trust.

## Documentation

| Guide | What it covers |
| :--- | :--- |
| [Installation](docs/installation.md) | All systems, installing from source, updating Orchard |
| [Checking your projects](docs/checking-projects.md) | `scan`, `status`, `outdated`, `audit`, and the two dashboards `serve` and `ui` |
| [Updating your projects](docs/updating-projects.md) | Choosing what to update, checks, commits, pull requests, and what to do when a project is skipped or fails |
| [Configuration](docs/configuration.md) | Every setting in `~/.orchard.json` |
| [Automation](docs/automation.md) | Scripts and CI, JSON output, exit codes |
| [Contributing](CONTRIBUTING.md) | Running the tests, building and releasing |

`orchard help update` lists all options of a command.

## License

MIT License. Created by William Asaba
