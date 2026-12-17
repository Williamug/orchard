# Orchard documentation

[Orchard](../README.md) › Documentation

New to Orchard? Start with [Installation](installation.md), then [Checking your projects](checking-projects.md).

## 1. [Installation](installation.md)

Install Orchard on Linux, macOS or Windows, with Composer or from source, and keep it up to date.

- [Requirements](installation.md#requirements)
- [Linux and macOS](installation.md#linux-and-macos)
- [With Composer](installation.md#with-composer)
- [Windows](installation.md#windows)
- [Check that it works](installation.md#check-that-it-works)
- [Updating Orchard](installation.md#updating-orchard)
- [From source](installation.md#from-source)

## 2. [Checking your projects](checking-projects.md)

See every project at a glance in your browser or terminal, and get a notification when one has a new problem.

- [Which projects Orchard finds](checking-projects.md#which-projects-orchard-finds)
- [In your browser: `serve`](checking-projects.md#in-your-browser-serve)
- [On one screen in the terminal: `ui`](checking-projects.md#on-one-screen-in-the-terminal-ui)
- [Every day, with notifications: `schedule` and `check`](checking-projects.md#every-day-with-notifications-schedule-and-check)
- [As plain output: `status`, `outdated` and `audit`](checking-projects.md#as-plain-output-status-outdated-and-audit)
  - [Laravel and PHP support](checking-projects.md#laravel-and-php-support)
  - [Vulnerabilities](checking-projects.md#vulnerabilities)

## 3. [Updating your projects](updating-projects.md)

Update many projects at once, run their tests, and get a commit or pull request for each.

- [The guided update](updating-projects.md#the-guided-update)
- [Choosing what to update](updating-projects.md#choosing-what-to-update)
  - [Only known vulnerabilities](updating-projects.md#only-known-vulnerabilities)
  - [Only certain packages](updating-projects.md#only-certain-packages)
  - [JavaScript packages too](updating-projects.md#javascript-packages-too)
- [Running tests after each update](updating-projects.md#running-tests-after-each-update)
- [Branches, commits and pull requests](updating-projects.md#branches-commits-and-pull-requests)
  - [What a commit contains](updating-projects.md#what-a-commit-contains)
  - [Pull requests](updating-projects.md#pull-requests)
- [When a project is skipped](updating-projects.md#when-a-project-is-skipped)
- [When an update fails](updating-projects.md#when-an-update-fails)

## 4. [Configuration](configuration.md)

Tell Orchard where your projects are with `orchard park`, and save your defaults in `~/.orchard.json`.

- [Where your projects are](configuration.md#where-your-projects-are)
- [All settings](configuration.md#all-settings)
- [Mistakes in the file](configuration.md#mistakes-in-the-file)

## 5. [Automation](automation.md)

Run Orchard in scripts and CI, with JSON output and exit codes.

- [Running without questions](automation.md#running-without-questions)
- [Exit codes](automation.md#exit-codes)
- [JSON output](automation.md#json-output)
  - [`scan` and `status`](automation.md#scan-and-status)
  - [`outdated`](automation.md#outdated)
  - [`audit`](automation.md#audit)
  - [`update`](automation.md#update)
  - [`check`](automation.md#check)

## More

- [Contributing](../CONTRIBUTING.md): running the tests, building the PHAR and releasing
- [Changelog](https://github.com/Williamug/orchard/releases): what changed in each release
- `orchard help <command>` lists every option of a command
