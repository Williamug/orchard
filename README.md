[![Tests](https://github.com/Williamug/orchard/actions/workflows/test.yml/badge.svg)](https://github.com/Williamug/orchard/actions/workflows/test.yml)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

# 🍃 Orchard

**Orchard** is a lightweight, high-performance PHP CLI tool designed for safe, centralized bulk dependency maintenance across multiple Laravel projects.

Whether you manage a handful of sites or a massive fleet of Laravel applications, Orchard provides a unified interface to scan, check and update them all, with safeguards for your uncommitted work.

---

## Key Features

*   **Smart Probing** — Instantly scan directories (flat or recursive) to discover Laravel projects.
*   **Unified Status** — Get a high-level table view of Laravel versions, PHP constraints, Git status, and Composer versions across your entire fleet.
*   **Outdated Reporting** — Aggregate `composer outdated` results from every project into a single, scanable report.
*   **Security Audit** — Find known vulnerabilities in the dependencies of all projects at once.
*   **Git Guard** — Built-in safety enforcement. Orchard **refuses** to update any project with uncommitted git changes, ensuring you never lose local work.
*   **Auto-Branching** — Automatically create dated Git branches (e.g., `chore/orchard-update-2026-02-19`) before running updates, following best-practice deployment workflows.
*   **Interactive Wizard** — Search and select projects, review what will happen, and retry failures.
*   **Terminal UI** — Browse, check and update all projects on one screen with `orchard ui`.
*   **Web Dashboard** — See the state of all projects in your browser with `orchard serve`. Read-only, and only on your computer.
*   **Targeted Updates** — Update one package everywhere, or only packages with known vulnerabilities.
*   **Checks** — Run your tests after each update, and see which projects broke.
*   **Commits and Pull Requests** — Optionally commit each update, or open a pull request for it on GitHub.
*   **Change Summary** — See which packages changed in each project, such as `laravel/framework v12.1.0 → v12.3.0`.
*   **Parallel Processing** — High-speed concurrent updates powered by Symfony Process, with smart CPU-aware throttling.
*   **Self-Update** — Keep Orchard current with a single command (`orchard self-update`).
*   **CI/CD Ready** — `scan`, `status`, `outdated`, `audit` and `update` support a `--json` flag for easy integration with automation scripts and monitoring dashboards.

---

## Requirements

- **PHP 8.2+** with the `mbstring` extension
- **Composer** (available in your PATH)
- **Git** (available in your PATH)
- **OS**: Linux, macOS, or Windows. The test suite runs on Linux and Windows.

---

## Installation

### Download (Recommended)

Each [release](https://github.com/Williamug/orchard/releases/latest) includes Orchard as a single PHAR file.

**Linux and macOS**:
```bash
curl -fL -o orchard.phar https://github.com/Williamug/orchard/releases/latest/download/orchard.phar
chmod +x orchard.phar
sudo mv orchard.phar /usr/local/bin/orchard
```

**Windows**:
1. Create a directory for your CLI tools, such as `C:\bin`, and save [orchard.phar](https://github.com/Williamug/orchard/releases/latest/download/orchard.phar) there.
2. In the same directory, create a file named `orchard.bat` with this content:
   ```batch
   @php "%~dp0orchard.phar" %*
   ```
3. Add the directory to your `PATH` environment variable.

Check that it works with `orchard --version`.

### From Source
```bash
git clone https://github.com/Williamug/orchard.git
cd orchard
composer install
php bin/orchard --version
```

To build the PHAR yourself, run `composer build`. It creates `dist/orchard.phar`.

---

## Usage Guide

### 1. Finding Projects (`scan`)
Use `scan` to verify which projects Orchard detects in a given directory. If the directory is itself a Laravel project, it is included.
```bash
# Scan current directory
orchard scan

# Scan a specific path recursively
orchard scan --path=path/to/your/projects --recursive

# Output results as JSON
orchard scan --json
```

`vendor` and `node_modules` directories are never scanned, so installed packages are not mistaken for projects.

### 2. Auditing Health (`status`)
The `status` command provides a bird's-eye view of your project versions and Git hygiene.
```bash
orchard status

# Check a specific path
orchard status -p path/to/your/projects
```

### 3. Checking for Updates (`outdated`)
Running `outdated` aggregates all direct dependency updates available across your projects.
```bash
orchard outdated

# Great for checking specialized project clusters
orchard outdated --path=path/to/your/projects --exclude=legacy-cms
```

### 4. Finding Vulnerabilities (`audit`)
Running `audit` checks the locked packages of every project for known security vulnerabilities, using `composer audit`.
```bash
orchard audit

# List every problem, with affected versions and links
orchard audit -v
```

The five most severe problems of each project are shown by default.

Packages that Composer lists as malware are reported too. Abandoned packages are only mentioned. The exit code is `1` if a project is vulnerable or could not be checked, so you can use it in CI. Advisories ignored in a project's `composer.json` stay ignored.

### 5. Bulk Maintenance (`update`)
The core of Orchard. Safely run `composer update` across your fleet.
```bash
# Update up to four projects at once
orchard update --parallel=4

# 🧙 Guided mode, the default in a terminal: pick projects, review, confirm
orchard update

# Update everything without questions
orchard update --no-interaction

# Update one package and its dependencies, where it is installed
orchard update --package=laravel/framework

# Update only packages with known vulnerabilities
orchard update --security

# Run the tests of each project after updating it
orchard update --check="php artisan test"

# Commit each successful update
orchard update --commit

# Commit to a new branch, push it and open a pull request on GitHub
orchard update --pull-request

# The "Safety First" Workflow: Dry run + Auto-branch
orchard update --auto-branch --dry-run
```

An update changes `composer.lock`, so Orchard skips that project as `DIRTY_GIT` next time until you commit or discard the change. With `--commit`, Orchard commits it for you.

> **Note:** `composer update` runs the scripts and plugins of each project, with your permissions. Only update projects you trust.

While updates run, Orchard shows what each project is doing. Results appear as soon as a project finishes, with the version changes of the packages it requires directly. Add `-v` to list indirect packages too.

A dry run never modifies your projects: it runs no `composer update` and creates no branches.

#### Guided mode

In a terminal, `orchard update` takes you through an update step by step:
1. **Select** projects from a list. Type to search, press space to select, and Ctrl+A to select everything listed.
2. **Review** what will be updated, what will be skipped and why, then confirm.
3. **Retry** failed updates at the end, for example after a network problem. If a failed update left changes behind, look at those first.

Orchard asks nothing with `--no-interaction` (`-n`), `--json` or `--dry-run`, when its input or output is not a terminal, or when the `CI` environment variable is set. Use `-n` in scripts that you start from a terminal. Use `--interactive` (`-i`) to choose projects for a dry run, or to pipe in answers.

On Windows, or when answers are piped in, the questions are plain text. Answer with project names or numbers separated by commas. If several projects share a name, use their numbers.

#### Targeted updates

`--package` can be repeated, and accepts `*`, as in `--package="filament/*"`. Dependencies of the package are updated too if it needs that. Projects without the package are skipped.

`--security` runs `composer audit` in each project and updates the affected packages. Afterwards it checks again: if your version constraints rule out a fix, Orchard names the packages that are still vulnerable and exits with `1`.

#### Checks

Checks are commands that must succeed after an update, such as your tests. Use `--check`, which can be repeated, or the `checks` setting. They run in the project directory, in order, and stop at the first failure. If one fails, the project is marked as failed and left as it is, so you can see what broke. Checks don't run if the update changed no packages.

Orchard doesn't run checks before the update, so a test that was already broken also fails the project. If your projects share a test database, use `--parallel=1` so that their tests don't disturb each other. Use `--no-checks` to ignore the configured checks once.

#### Commits and pull requests

Orchard only commits or pushes if you ask for it on the command line. There is no setting that turns this on permanently.

`--commit` commits each successful update to the current branch, or to the update branch with `--auto-branch`. The message lists the changed packages. The commit contains only the files that changed while Composer ran, not files that your checks created. Composer scripts can change more than `composer.lock`: `php artisan boost:update`, for example, rewrites your AI guidelines. Orchard names such files in its output and in the commit message. Failed updates and failed checks are never committed. Your commit hooks run as usual.

`--pull-request` creates the update branch, commits, pushes the branch and opens a pull request on GitHub. It needs the [GitHub CLI](https://cli.github.com), logged in with `gh auth login`.
- The pull request goes to the branch you were on, so switch to your main branch first. Orchard warns you if it isn't the default branch on GitHub. It never pushes to that branch, and never force-pushes.
- A project is skipped as `UNPUSHED_BASE` if that branch has commits you haven't pushed, because the pull request would publish them too.
- Projects that share a repository share a pull request.
- Afterwards, Orchard returns to the branch you were on. The `vendor` directory keeps the updated packages, so run `composer install` if you want the previous ones back before merging.
- If pushing or opening the pull request fails, the project stays on the update branch. Run the same command again that day to continue.

Combine them with `--check` to run the project's own checks, so that only updates that pass are committed or pushed.

#### Branches and failures

With `--auto-branch`, a project is skipped if the branch already exists, unless that branch is checked out and clean. In that case Orchard continues on it.

When an update fails, Orchard shows Composer's error and leaves the project as it is, so you can inspect it. Set `timeout` (in seconds) in your configuration to fail updates that take too long.

### 6. Everything on One Screen (`ui`)
Browse all your projects and update them without leaving the screen:
```bash
orchard ui
```

The list shows each project's Laravel version, git state, outdated packages and known vulnerabilities. `3 (high)` means that three packages are vulnerable, and that the most severe problem is rated high. The checks run in the background, so you can start right away. If one shows `unknown`, open the project to see why.

| Key | What it does |
| :--- | :--- |
| `↑` `↓` | Move, or scroll |
| `Enter` | Open a project to see its outdated packages and vulnerabilities |
| `Space`, `a` | Select a project, or all listed projects |
| `/` | Find projects by name. `Esc` clears the search |
| `u` | Update the selected projects, or the highlighted one if none is selected |
| `s` | The same, but only packages with known vulnerabilities |
| `r` | Check everything again |
| `q` | Quit |

Orchard always shows what an update will do and waits for you to confirm it. Failed projects stay selected, so you can press `u` again to retry. Press `Ctrl+C` twice to stop running updates.

Updates follow your configuration, including `parallel`, `auto_branch` and `checks`. To commit updates or open pull requests, use `orchard update`. The screen needs at least 60 × 10 characters, and does not work on Windows.

### 7. Dashboard in Your Browser (`serve`)
Show the same information on a web page:
```bash
orchard serve

# Show the projects in another folder
orchard serve --path=path/to/your/projects

# Use another port
orchard serve --port=9000
```

Open the address it prints, by default `http://127.0.0.1:8484`. You can sort, filter and search the projects, and open one to see its vulnerabilities and outdated packages. **Check again** looks for new projects and repeats all checks. The page follows your system's light or dark theme, or the one you choose at the top. Press `Ctrl+C` to stop.

The page is read-only: it cannot update or change your projects. It is only reachable from this computer, where anyone who is logged in can open it while Orchard runs. It works on Windows too.

### 8. Self-Update (`self-update`)
If you are running the PHAR version, you can update Orchard itself to the latest release:
```bash
orchard self-update
```

The download is only installed if it matches the SHA-256 checksum published by GitHub. If Orchard is installed in a system directory such as `/usr/local/bin`, run the command with `sudo`.

On Windows, v1.1.0 cannot replace itself. Download the new version manually once; later versions can update themselves.

---

## Skipped and Failed Projects

`update` gives a reason for every project it skips or could not prepare:

| Reason | Meaning | What to do |
| :--- | :--- | :--- |
| `DIRTY_GIT` | The repository has uncommitted changes | Commit or stash them |
| `NOT_GIT_REPO` | The project is not in a git repository | Run `git init` and commit |
| `BRANCH_EXISTS` | The update branch exists but is not checked out | Check it out to continue on it, or delete it |
| `UNPUSHED_BASE` | `--pull-request` needs a checked out branch that is on the remote, without unpushed commits | Push your commits, or switch to your main branch |
| `BRANCH_FAILED` | Git could not create the update branch | See the error shown below the project |
| `NOT_INSTALLED` | No package given with `--package` is in `composer.lock` | Nothing |
| `NOT_VULNERABLE` | `--security` found no known vulnerabilities | Nothing |
| `AUDIT_FAILED` | `--security` could not check the project | See the error shown below the project |
| `DRY_RUN` | The project would be updated | Run again without `--dry-run` |

---

## JSON Output

`scan`, `status`, `outdated`, `audit` and `update` accept `--json`.

| Command | Structure |
| :--- | :--- |
| `scan` | List of `name`, `path`, `laravel_version`, `php_constraint`, `git_status` |
| `status` | The same, plus `composer` (the Composer version) |
| `outdated` | List of `project`, `path`, `failed`, `error`, `packages` (as returned by `composer outdated`) |
| `audit` | List of `project`, `path`, `failed`, `error`, `vulnerabilities` (list of `package`, `version`, `severity`, `title`, `id`, `affected_versions`, `link`), `abandoned` (list of `package`, `replacement`) |
| `update` | `summary` (`updated`, `skipped`, `failed`, `total_time`) and `projects` (list of `name`, `path`, `status`, `reason`, `duration`, `branch`, `packages`, `warning`, `commit`, `pull_request`, `base`, `other_files`, `changes`, `error`) |

Each entry in `changes` has `name`, `from`, `to` and `direct`. `from` is `null` for added packages, and `to` is `null` for removed ones.

`packages` lists what a targeted update was limited to, and is empty for full updates. `warning` names packages that are still vulnerable after `--security`. `commit` is a short hash and `pull_request` a URL, or `null`. `base` is the branch that the pull request is for. `other_files` lists committed files other than `composer.lock`.

`git_status` is `clean`, `dirty` or `NOT_GIT_REPO`. An update's `status` is `success`, `skipped` or `failed`. Times are in seconds.

If the command itself cannot run, the output is `{"error": "…"}` and the exit code is `2`.

---

## Configuration

Set persistent defaults by creating a `~/.orchard.json` file. This is ideal for excluding legacy projects or setting your default projects path.

```json
{
  "base_path": "~/path/to/your/projects",
  "parallel": 4,
  "recursive": true,
  "exclude": ["abandoned-project", "experimental-v3"],
  "auto_branch": false,
  "branch_prefix": "chore/deps-update",
  "timeout": 300,
  "checks": ["php artisan test"]
}
```

| Setting | Meaning | Default |
| :--- | :--- | :--- |
| `base_path` | Directory to scan. Absolute, or starting with `~/` | Current directory |
| `parallel` | Number of projects to update at once, up to twice your CPU cores | `2` |
| `recursive` | Scan all subdirectories, not only the first level | `false` |
| `exclude` | Directory names of projects to ignore | `[]` |
| `auto_branch` | Create an update branch before each update | `false` |
| `branch_prefix` | Start of the branch name. The date is appended | `chore/orchard-update` |
| `timeout` | Seconds allowed for each Composer command and each check. `0` means no limit | `0` |
| `checks` | Commands that must succeed after each update | `[]` |

**Resolution Priority:**
1.  Explicit CLI Flags (e.g., `--parallel=10`)
2.  `~/.orchard.json` values
3.  Internal Defaults (2 parallel processes, current directory)

`--exclude` replaces the configured list, it does not add to it.

Orchard stops with exit code `2` if the file is not valid JSON, contains an unknown setting or a wrong value, or if `base_path` does not exist.

---

## The Orchard Safety Pledge

Orchard is built for developers who care about stability. We follow strict safety rules:

1.  **Strict Git Isolation**: If `git status` shows uncommitted changes, Orchard skips the project. No exceptions. This is checked again right before each repository is updated. Projects sharing a repository are checked together, once per run.
2.  **No Constraint Tampering**: Orchard runs `composer update`. It **never** touches your `composer.json` version ranges.
3.  **No Ghost Commits**: Orchard **never** runs `git commit` or `git push` unless you pass `--commit` or `--pull-request`. Even then, it never pushes to the branch you were on, never force-pushes and never merges. You remain in control of the final merge.
4.  **Error Isolation**: A crash or failure in one project is isolated. Orchard continues with the rest and provides a summary report at the end.

---

## Exit Codes

| Code | Meaning |
| :--- | :--- |
| `0` | **Success** — Nothing failed. Projects may have been skipped. |
| `1` | **Warning** — An update or check failed, vulnerabilities remain after `update --security`, `audit` found vulnerabilities or could not check a project, or `self-update` failed. |
| `2` | **Error** — Invalid configuration, path or combination of options. |

---

## Development & Testing

To run the test suite:
```bash
composer install
./vendor/bin/phpunit --testdox
```

### Releasing
1. Set `VERSION` in `src/Application.php` and merge it into `main`.
2. Tag that commit with the same version and push the tag, for example `git tag v1.2.0 && git push origin v1.2.0`.

GitHub Actions then runs the tests, builds the PHAR and publishes the release. It stops if the PHAR's version does not match the tag. Create only the tag, not the release itself.

---

## License
MIT License. Created by William Asaba
