# <img src="docs/images/logo.svg" width="40" height="40" alt="" align="top"> Orchard

[![Tests](https://github.com/Williamug/orchard/actions/workflows/test.yml/badge.svg)](https://github.com/Williamug/orchard/actions/workflows/test.yml)
[![Latest release](https://img.shields.io/github/v/release/Williamug/orchard)](https://github.com/Williamug/orchard/releases/latest)
[![Downloads](https://img.shields.io/github/downloads/Williamug/orchard/total?label=downloads)](https://github.com/Williamug/orchard/releases)
[![Packagist downloads](https://img.shields.io/packagist/dt/williamug/orchard?label=packagist)](https://packagist.org/packages/williamug/orchard)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

**Keep all your Laravel projects up to date and secure, from one place.**

**[Install](docs/installation.md)** · **[Check projects](docs/checking-projects.md)** · **[Update projects](docs/updating-projects.md)** · **[Configure](docs/configuration.md)** · **[Automate](docs/automation.md)** · **[All docs](docs/README.md)**

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/dashboard-dark.png">
  <img src="docs/images/dashboard-light.png" alt="The Orchard dashboard: eight example projects with their Laravel version and its support, git state, when their packages were last updated, and their outdated and vulnerable packages">
</picture>

## Why Orchard?

If you look after more than a few Laravel projects, you know the routine: open each one, check what is outdated, look for vulnerabilities, run `composer update`, run the tests, commit, and move on to the next. It takes hours, so it gets postponed, and old packages with known security holes stay in production.

Orchard does this for all your projects at once:

- **See where you stand.** Which projects have known vulnerabilities, in Composer or npm packages? Which run a Laravel or PHP version that no longer gets security fixes? Which haven't been updated for months?
- **Update them together.** All packages, a single one, or only the vulnerable ones, for Composer, npm or both.
- **Know what broke.** Run each project's tests after its update.
- **Stay in control.** Your unfinished work is never touched, and nothing is committed or pushed unless you ask for it.

Orchard is a command-line tool. It needs nothing installed in your projects, and runs on Linux, macOS and Windows.

## Features

### Every project at a glance

`orchard serve` opens a dashboard in your browser. Sort by the most severe vulnerability or by the oldest update, filter, search, and click a project's uncommitted changes to see which files they are. Each project has its own page with every advisory, linked:

<img src="docs/images/project-page.png" alt="The page of the example project billing-api: Laravel 11 without security fixes, two uncommitted files, and its vulnerable Composer packages with links to each advisory">

### The same in your terminal, with updates

`orchard ui` shows your projects on one screen. Select some, press `u` to update them or `s` to fix only known vulnerabilities, and review the plan before anything runs:

<img src="docs/images/terminal-update.png" alt="The update preview in orchard ui: five example projects with the packages that will be updated, and three skipped because they have uncommitted changes">

### Told when something new turns up

`orchard schedule` checks every project once a day and shows a desktop notification when one has a new vulnerability, or when its Laravel or PHP version is about to lose security fixes. Only what is new is reported, once. See [Checking your projects](docs/checking-projects.md#every-day-with-notifications-schedule-and-check).

### Updates you can merge

`orchard update` updates many projects in parallel, runs your checks, such as `php artisan test`, and can open a pull request for each project that passes, even while you are in the middle of other work. See [Updating your projects](docs/updating-projects.md).

## Quick start

### 1. Install

You need PHP 8.2 or newer with the `mbstring` extension, Composer and Git.

```bash
curl -fL -o orchard.phar https://github.com/Williamug/orchard/releases/latest/download/orchard.phar
chmod +x orchard.phar
sudo mv orchard.phar /usr/local/bin/orchard
```

On Windows, with Composer, or from source, see [Installation](docs/installation.md).

### 2. Tell Orchard where your projects are

```bash
orchard scan
```

If you use Laravel Herd, Valet or Lerd, Orchard finds the folders you already use there, and asks whether to keep using them. Otherwise, go to the folder with your projects and park it, as you would with Valet:

```bash
cd ~/sites
orchard park
```

That's all. Every command now works from any folder.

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
| Add another folder with projects, or see which ones Orchard uses | `orchard park`, `orchard parked` |
| See all projects in my browser | `orchard serve` |
| See and update projects on one screen in the terminal | `orchard ui` |
| List known vulnerabilities, in Composer and npm packages | `orchard audit` |
| Find Laravel and PHP versions that no longer get security fixes | `orchard status` |
| See which projects need attention from my menu bar | `orchard menubar install` |
| Get a notification when a project has a new vulnerability | `orchard schedule` |
| List outdated packages | `orchard outdated` |
| See which projects use a package, and at which version | `orchard uses livewire/livewire` |
| Choose projects and update them | `orchard update` |
| Fix only known vulnerabilities | `orchard update --security` |
| Update a project that Composer refuses to update, such as one on Laravel 10 | [`orchard update --allow-vulnerable`](docs/updating-projects.md#when-composer-blocks-vulnerable-versions) |
| Update npm packages too, or only them | `orchard update --npm`, `orchard update --only=npm` |
| Update one package everywhere | `orchard update --package=laravel/framework` |
| Upgrade a package to a new major version, such as Livewire 3 to 4 | `orchard upgrade livewire/livewire --check="php artisan test" --pull-request` |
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
| [Installation](docs/installation.md) | All systems, Composer, installing from source, updating Orchard |
| [Checking your projects](docs/checking-projects.md) | The dashboards `serve` and `ui`, and `scan`, `status`, `outdated` and `audit` |
| [Updating your projects](docs/updating-projects.md) | Choosing what to update, checks, commits, pull requests, and what to do when a project is skipped or fails |
| [Configuration](docs/configuration.md) | Every setting in `~/.orchard.json` |
| [Automation](docs/automation.md) | Scripts and CI, JSON output, exit codes |
| [Contributing](CONTRIBUTING.md) | Running the tests, building and releasing |

`orchard help update` lists all options of a command.

## License

MIT License. Created by William Asaba
