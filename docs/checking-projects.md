# Checking your projects

[Orchard](../README.md) › [Documentation](README.md) › Checking your projects

Nothing on this page changes your projects, except updates that you confirm in `orchard ui`.

- [Which projects Orchard finds](#which-projects-orchard-finds)
- [In your browser: `serve`](#in-your-browser-serve)
- [On one screen in the terminal: `ui`](#on-one-screen-in-the-terminal-ui)
- [In the menu bar: `menubar`](#in-the-menu-bar-menubar)
- [Every day, with notifications: `schedule` and `check`](#every-day-with-notifications-schedule-and-check)
- [As plain output: `status`, `outdated` and `audit`](#as-plain-output-status-outdated-and-audit)
- [Where a package is used: `uses`](#where-a-package-is-used-uses)

## Which projects Orchard finds

```bash
orchard scan
```

A project is a directory whose `composer.json` requires `laravel/framework`. Orchard looks in your [parked folders](configuration.md#where-your-projects-are), or in the current directory if you haven't parked any, and in the directories directly inside them.

These options work with every command on this page, and with `update`:

| Option | Meaning |
| :--- | :--- |
| `--path`, `-p` | Look in another directory |
| `--recursive`, `-r` | Look in all subdirectories, not only the first level |
| `--exclude=old-app,demo` | Ignore projects with these directory names |

`vendor` and `node_modules` are never searched. Projects inside another project's `tests` folder are ignored too, because they are examples for its tests.

## In your browser: `serve`

```bash
orchard serve
```

Open the address it prints, by default `http://127.0.0.1:8484`. If that port is in use, Orchard takes the next free one. Use `--port` to choose one yourself, and `Ctrl+C` to stop.

When you update Orchard while the dashboard runs, the dashboard restarts as the new version by itself, and open pages reload. On Windows, start it again yourself.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/dashboard-dark.png">
  <img src="images/dashboard-light.png" alt="The browser dashboard with eight example projects, their Laravel versions, git state, when their packages were updated, and their outdated and vulnerable packages">
</picture>

You can sort, filter and search the projects. Results appear as the checks finish. **Check again** looks for new projects and repeats all checks.

- **Packages updated** is when `composer.lock` or `package-lock.json` was last committed. Sort by it to find the projects that have waited longest.
- **↗ update waiting in pull request #27** means that `orchard update --pull-request` made an update that isn't merged yet. Until it is, the checks show the project without it. See [Pull requests](updating-projects.md#pull-requests).
- **Uncommitted changes (5)** shows how many files have changed since the last commit. Click it to list them: their names and whether they changed, are new or were deleted, but not their content. Each project's page lists them too, with the date of the last commit.

Open a project to see everything about it: its Laravel and PHP versions and how long they get fixes, its uncommitted files, its vulnerable Composer and npm packages with links to each advisory, and its outdated packages.

Above the vulnerable packages, you can narrow them down, Composer and npm together:
- **Search vulnerabilities** looks in everything: severity, package, version, problem and CVE number. Every word has to match, so `high laravel` finds the severe problems in Laravel's packages.
- Filter by **severity**, by **package**, or by words in the **problem** or its CVE number. Filters and search work together.

<img src="images/project-page.png" alt="The page of the example project billing-api: Laravel 11 without security fixes, two uncommitted files, and its vulnerable packages, filtered to those with high severity">

The page is private and read-only:
- It cannot update or change your projects.
- Only your computer can open it, not others on your network.
- There is no login, so other people who are logged in to the same computer can open it while it runs.

## On one screen in the terminal: `ui`

```bash
orchard ui
```

<img src="images/terminal-dashboard.png" alt="orchard ui in a terminal, listing eight example projects with their Laravel version, git state, outdated packages and vulnerabilities">

`dirty (3)` means three files have uncommitted changes. Open the project to see which, and when its last commit and package update were. `↗` means an update waits in a pull request: the project's page links to it.

`1 (critical)` means that one package is vulnerable, and that the most severe problem is rated critical. Composer and npm packages are counted together; open the project to see them separately. If a check shows `unknown`, open the project to see why.

Both dashboards check npm packages the way `orchard audit` does, if npm is installed.

| Key | What it does |
| :--- | :--- |
| `↑` `↓` | Move, or scroll |
| `Enter` | Open a project |
| `Space`, `a` | Select a project, or all listed projects |
| `/` | Find projects by name |
| `f`, `F` | Show the next or previous group of projects: vulnerable, outdated, with uncommitted changes, with an update waiting to be merged, without security fixes for Laravel or PHP, or those that could not be checked |
| `Esc` | Clear the search and the filter |
| `u` | Update the selected projects, or the highlighted one if none is selected |
| `s` | The same, but only packages with known vulnerabilities |
| `r` | Check everything again |
| `q` | Quit |

On a project's page, you can narrow down its vulnerabilities:

| Key | What it does |
| :--- | :--- |
| `/` | Search in severity, package, version, problem and CVE number. Every word has to match, as in `high laravel` |
| `f`, `F` | Show only the next or previous severity |
| `p`, `P` | Show only the next or previous package |
| `Esc` | Show everything again. Press it once more to go back to the list |

Updates are shown first and need your confirmation. In this preview, `1` and `2` switch Composer and npm packages on or off; with `s`, npm packages are fixed with `npm audit fix`. Projects with uncommitted changes are skipped, and the preview says so.

<img src="images/terminal-update.png" alt="The update preview in orchard ui: five example projects with the packages that will be updated, and three skipped because they have uncommitted changes">

Updates follow your configuration, including `parallel`, `auto_branch` and `checks`. Failed projects stay selected, so you can press `u` to try again. Press `Ctrl+C` twice to stop running updates.

To commit updates or open pull requests, use [`orchard update`](updating-projects.md) instead. The screen needs at least 60 × 10 characters, and is not available on Windows.

## In the menu bar: `menubar`

The [menu bar app](https://github.com/Williamug/orchard-desktop) keeps an eye on your projects all day: a leaf in the menu bar, or in the system tray on Windows and Linux, that turns amber when Laravel or PHP support ends and red for vulnerabilities. Its menu lists the projects that need attention, and opens them in the dashboard or your editor. It can also fix a project's vulnerabilities, or those of all projects, each in its own pull request, after you confirm.

<img src="images/menubar.png" width="803" alt="Orchard's red leaf in the menu bar, and its menu with eight example projects and their vulnerabilities. The menu of acme-store lists its vulnerable packages and a pull request whose checks passed">

```bash
orchard menubar install     # Install it, or update it. From version 0.3.0, its menu offers new versions too
orchard menubar remove      # Remove it, and its start at login (macOS and Linux)
```

`install` downloads the latest release, checks it against the checksum GitHub publishes, and starts it. If the latest version is already installed, it says so and changes nothing; `--force` installs it again:

| System | Where it goes |
| :--- | :--- |
| macOS | `/Applications/Orchard.app`, or `~/Applications` without permission for `/Applications`. Only an earlier version of the app is replaced, never another app called Orchard |
| Linux | `~/.local/bin/orchard-menubar.AppImage`, with an entry in your desktop's menu. AppImages need FUSE, often the `libfuse2` package |
| Windows | Orchard's installer opens, and adds Orchard to the Start menu |

The app isn't signed, which costs money that a free tool doesn't have. Installed by Orchard rather than downloaded in a browser, it opens without macOS or Windows warning about that. You can also [download it yourself](https://github.com/Williamug/orchard-desktop/releases/latest).

The app runs `orchard check` every six hours, or once a day or week if you choose so in its menu, and announces new problems itself. If you also use `schedule`, you get each notification twice, so `install` suggests removing the daily check with `orchard schedule --remove`.

## Every day, with notifications: `schedule` and `check`

New vulnerabilities are published every week. Orchard can check your projects once a day and show a desktop notification when something new turns up, so you don't have to remember to look.

```bash
orchard schedule
```

From then on, Orchard checks every project at 9:00 and tells you about:

- **New vulnerabilities** in Composer and npm packages, such as "billing-api: critical vulnerability in laravel/framework"
- **Laravel and PHP versions** that will lose their security fixes within 90 days, and again when they have lost them

Only what is new is reported: the first check notes what is already known, and each problem is reported once. A check that fails, for example without a network, reports nothing as new or as fixed. Open `orchard serve` to see everything, and fix vulnerabilities with [`orchard update --security`](updating-projects.md#only-known-vulnerabilities).

| Option | Meaning |
| :--- | :--- |
| `--time=18:30` | Check at another time of day |
| `--path=~/work` | Check another folder. By default, the job checks your [parked folders](configuration.md#where-your-projects-are), and needs at least one if you leave this out |
| `--recursive`, `--exclude=demo`, `--no-npm` | Passed on to every check |
| `--remove` | Stop the daily check |

Run `orchard schedule` again to change the time or the options: it replaces the earlier job.

| System | Runs with | If the computer is asleep or off at that time |
| :--- | :--- | :--- |
| macOS | launchd, in `~/Library/LaunchAgents` | Runs when the Mac wakes; skipped if it was off |
| Linux | your crontab | Skipped. Notifications need `notify-send` (libnotify) |
| Windows | Task Scheduler, as "Orchard check" | Skipped |

Each check writes what it found to `~/.orchard/check.log` (not on Windows). Orchard keeps the last check's results in `~/.orchard/last-check.json`; delete it to start over.

To check now, run the same check yourself:

```bash
orchard check
```

It prints and notifies only what is new since the last check. `--no-notify` leaves out the notification, and `--json` gives the result for scripts. `orchard check --last` shows everything the last check found, new or not, without checking again. Updating Orchard with `self-update` keeps the daily check, because it runs the same file.

## As plain output: `status`, `outdated` and `audit`

```bash
orchard status      # Laravel and PHP versions and their support, git state, when packages were updated
orchard outdated    # Outdated packages that your projects require directly
orchard audit       # Known vulnerabilities, most severe first
```

`outdated` and `audit` read the versions in `composer.lock`, so a project's packages don't need to be installed.

## Where a package is used: `uses`

Before you upgrade a package across your projects, see where it is and how far behind each project is:

```bash
orchard uses livewire/livewire     # A Composer package
orchard uses vite                  # An npm package; also @inertiajs/vue3
```

```
◢◤ Orchard – livewire/livewire (composer), latest v4.4.13

Project            Requires     Installed
client-portal      ^3.0         v3.4.8      new major version: 4
booking-app        4.0          v4.0.0      composer.json stops at an older version
inventory          ^4.1         v4.4.8      update available
analytics          indirectly   v4.4.13     latest

4 project(s) use livewire/livewire.
1 can update within their constraint: "orchard update --package=livewire/livewire"
1 require an older version: "orchard upgrade livewire/livewire" raises their constraint.
1 need a new major version, which can break things. Read its upgrade guide, then "orchard upgrade livewire/livewire".
1 use it only because another package needs it, so their own constraints decide its version.
```

The oldest versions come first.

- **Requires** is the constraint in `composer.json` or `package.json`, with `(dev)` for development packages. **Indirectly** means the project doesn't require it itself, but another package does.
- **Installed** is the version in the lock file.
- The last column compares it with the latest stable version:
  - **update available**: the constraint allows a newer version, and `orchard update` installs it.
  - **stops at an older version**: the same major version has a newer release, but the constraint doesn't allow it.
  - **new major version**: one that can break things. Upgrading takes a new constraint and changes to your code. [`orchard upgrade`](updating-projects.md#to-a-new-major-version-upgrade) does the first part.

`uses` reads `composer.json`, `package.json` and their lock files, so packages don't need to be installed. It asks Composer or npm only for the latest version, once, from the first project's repositories, so private packages work too. Use `--json` for [scripts](automation.md#uses).

### Laravel and PHP support

`status` colours versions that get no security fixes red, and versions that get only security fixes yellow. Below the table, it lists the ones that get no security fixes, or will not within 90 days:

```
Laravel and PHP versions without security fixes, now or within 90 days
  ✖ advances       Laravel 10   no security fixes since 4 Feb 2025
  ✖                PHP 8.1      no security fixes since 31 Dec 2025
  ⚠ signal-bridge  Laravel 12   security fixes only, until 24 Feb 2027
```

- **Laravel**: the version in `composer.lock`.
- **PHP**: Orchard can't see what your servers run. It uses `config.platform.php` in `composer.json` if the project sets it, and otherwise the lowest version that `require.php` allows. For `^8.2`, that is 8.2.
- **The dates** come from [endoflife.date](https://endoflife.date) and ship with Orchard, so this works offline. `orchard self-update` brings new ones. A version that is newer than Orchard's dates is shown as unknown.

Both dashboards show the same: a mark under the Laravel version, the dates on each project's page, and in `serve` a filter for these projects.

### Vulnerabilities

`audit` checks Composer packages, and JavaScript packages with npm. It shows the five most severe problems of each, separately. Add `-v` to list all of them, with affected versions and links.

- Packages that Composer lists as malware are reported too.
- Abandoned packages are mentioned, but don't count as a problem.
- Advisories that a project ignores in its `composer.json` stay ignored.

JavaScript packages are read from `package-lock.json`, so `node_modules` doesn't need to be installed.
- **Only npm is supported.** Projects that use Yarn, pnpm or Bun are listed as not checked. Yarn 1 has its own audit, but it relies on a service that npm retired, and finds nothing.
- **Without npm on your computer**, Orchard says so and only checks Composer packages.
- **`--no-npm`** checks only Composer packages.

For scripts and CI, see [Automation](automation.md).

---

[← Installation](installation.md) · [All documentation](README.md) · [Updating your projects →](updating-projects.md)
