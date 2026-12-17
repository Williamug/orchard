# Updating your projects

[Orchard](../README.md) › [Documentation](README.md) › Updating your projects

- [The guided update](#the-guided-update)
- [Choosing what to update](#choosing-what-to-update)
- [Running tests after each update](#running-tests-after-each-update)
- [Branches, commits and pull requests](#branches-commits-and-pull-requests)
- [To a new major version: `upgrade`](#to-a-new-major-version-upgrade)
- [When a project is skipped](#when-a-project-is-skipped)
- [When an update fails](#when-an-update-fails)
- [When Composer blocks vulnerable versions](#when-composer-blocks-vulnerable-versions)

## The guided update

```bash
orchard update
```

1. **Select** projects. Type to search, press space to select, and `Ctrl+A` to select everything listed.
2. **Choose** Composer packages, npm packages or both. Both are chosen; press space to untick one. Orchard only asks when npm is installed and a selected project has a `package-lock.json`.
3. **Review** what will be updated, what will be skipped and why, then confirm.
4. **Retry** updates that failed, for example because of a network problem.

While updates run, you see what each project is doing. When one finishes, you see which of the packages it requires directly have changed, such as `laravel/framework v12.60.0 → v12.77.0`. Add `-v` to list indirect packages too.

| Option | Meaning |
| :--- | :--- |
| `--dry-run` | Show what would happen. Runs no update and creates no branches |
| `--no-interaction`, `-n` | Update all projects without questions |
| `--parallel=4` | Update up to four projects at the same time. The default is 2 |

With `--dry-run`, Orchard covers all projects without asking. Add `--interactive` (`-i`) to choose some.

On Windows, or when answers are piped in, the questions are plain text. Answer with project names or numbers, separated by commas. If several projects share a name, use their numbers.

## Choosing what to update

### Only known vulnerabilities

```bash
orchard update --security
```

This updates only the packages with known vulnerabilities, and then checks again. If your version constraints rule out a fix, Orchard names the packages that are still vulnerable. Packages that [Composer blocks](#when-composer-blocks-vulnerable-versions) don't stop the others from being fixed.

### Only certain packages

```bash
orchard update --package=laravel/framework
orchard update --package="filament/*" --package=livewire/livewire
```

Dependencies of the package are updated too, if it needs that. Projects that don't have the package are skipped.

### JavaScript packages too

The guided update asks whether to update Composer packages, npm packages or both. Without questions, such as in scripts and with `--no-interaction`, Orchard updates Composer packages only, unless you say otherwise:

```bash
orchard update --npm                # Composer, then npm
orchard update --only=npm           # npm alone
orchard update --only=composer      # Composer alone, without asking
orchard update --security --npm     # Fix known vulnerabilities in both
```

npm updates projects that have a `package-lock.json`:

- **Without `--security`**, it runs `npm update`.
- **With `--security`**, it runs `npm audit fix`. A project whose only problems are in npm packages gets just that.

Both stay within the versions that `package.json` allows. Orchard never runs `npm audit fix --force`, which can install breaking versions. If npm can only fix some problems without one, Orchard says how many are left.

The checks run after npm, so `--check="npm run build"` can confirm that the front end still builds. Commits and pull requests include `package-lock.json`, and list the packages that `package.json` names.

If npm fails after Composer has succeeded, Orchard keeps Composer's update, puts `package.json` and `package-lock.json` back as they were, and shows npm's error.

Projects that use Yarn, pnpm or Bun are updated with Composer only, and skipped with `--only=npm`. `--npm` and `--only=npm` can't be combined with `--package`. To include npm in scripts too, set [`"npm": true`](configuration.md); `--no-npm` turns it off once.

In `orchard ui`, the confirmation screen has the same choice: press `1` for Composer packages and `2` for npm packages. Both are on.

## Running tests after each update

```bash
orchard update --check="php artisan test"
```

A check is any command that must succeed after an update. You can repeat `--check`, or use the [`checks` setting](configuration.md) to always run them. `--no-checks` ignores the setting once.

- Checks run in the project directory, in order, and stop at the first failure.
- If one fails, the project counts as failed. The update is not undone, so you can see what broke.
- They don't run if the update changed no packages.
- Orchard doesn't run them before the update, so a test that was already broken fails the project too.
- If your projects share a test database, use `--parallel=1` so that their tests don't disturb each other.

## Branches, commits and pull requests

By default, Orchard leaves the changes uncommitted in your current branch. You can ask for more:

| Option | What happens after a successful update |
| :--- | :--- |
| *(none)* | `composer.lock` is changed, and you commit it |
| `--commit` | Orchard commits it to the current branch |
| `--auto-branch` | The update is done on a new branch, such as `chore/orchard-update-2026-12-15` |
| `--auto-branch --commit` | The update is committed to that new branch |
| `--pull-request` | The update is committed to a new branch, which is pushed, and a pull request is opened on GitHub |

Failed updates and failed checks are never committed. To be sure that only working updates are, add `--check`.

With `--commit` and `--auto-branch`, the update happens in your project folder, so projects with uncommitted changes are skipped. `--pull-request` works in a separate copy instead, [as described below](#pull-requests).

There is deliberately no setting that turns on commits or pull requests permanently.

### What a commit contains

The message lists the changed packages. The commit contains the files that changed while Composer ran, but not files that your checks created.

This can be more than `composer.lock`, because projects can run scripts after an update. `php artisan boost:update`, for example, rewrites your AI guidelines. Orchard names such files in its output and in the commit message.

Your commit hooks run as usual.

### Pull requests

`--pull-request` needs the [GitHub CLI](https://cli.github.com), logged in with `gh auth login`.

**Your project folder is never touched.** Orchard makes a separate, temporary copy of the repository, starting from what is on GitHub. The update, the checks and the commit happen there. The copy is deleted afterwards. So:

- Projects with uncommitted changes are updated too, and those changes stay where they are.
- Commits that you haven't pushed are never published.
- Your branch and your installed packages stay as they are.

The pull request goes to the branch you are on, as it is on GitHub. Orchard warns you if that isn't the default branch. To choose another branch without switching, use `--base`:

```bash
orchard update --pull-request --base=main
```

- Files at the top of the project that git ignores, such as `.env` or `boost.json`, are copied too. Composer scripts and checks such as `php artisan test` often need them. Being ignored, they are never committed. Folders such as `vendor` and `storage` are not copied, and neither are files over 1 MB.
- Composer installs the packages in the copy from scratch, so the first update takes a bit longer. Composer's cache makes it fast.
- Projects in the same repository share a pull request.
- If pushing or opening the pull request fails, the update branch is kept. Run the same command again that day to continue.

**Until you merge it, your folder doesn't have the update**, so the dashboards and `orchard status` still show the vulnerabilities and outdated packages it fixes. They say that an update is waiting, and link to its pull request. Once you merge it and pull, they show the result. If you close a pull request without merging, delete its branch, such as `git branch -D chore/orchard-update-2026-12-15`, and Orchard stops showing it.

## To a new major version: `upgrade`

`orchard update` stays within the versions that each `composer.json` allows, so it never installs a new major version, such as Livewire 4 for a project that requires `^3.0`. `orchard upgrade` does:

```bash
orchard uses livewire/livewire                                   # See where it is first
orchard upgrade livewire/livewire --dry-run                      # What would change
orchard upgrade livewire/livewire --check="php artisan test" --pull-request
```

```
◢◤ Orchard – upgrade livewire/livewire to ^4.0, latest v4.4.13

Project         Requires   Installed   Will require
client-portal   ^3.0       v3.4.8      ^4.0
booking-app     4.0        v4.0.0      ^4.0

  ⚠ inventory — skipped (Already allows v4.4.13)
  ⚠ analytics — skipped (Only another package requires it)
```

1. Orchard finds the projects that require the package and don't allow its latest version yet. By default it requires the latest major version, such as `^4.0`. Choose another with `--to`, such as `--to=^4.2`.
2. In a terminal, you select the projects and confirm, as with `update`.
3. Each project runs `composer require livewire/livewire:^4.0 --with-all-dependencies`, with `--dev` for development packages. Composer updates what depends on the package too.
4. Your [checks](#running-tests-after-each-update) run. **This matters more than for updates**, because new major versions change things. Orchard says so when no checks are set.
5. With `--commit` or `--pull-request`, the commit and pull request say which constraint changed and which checks passed.

**An upgrade always happens on a new branch**, such as `chore/orchard-update-2026-12-16-livewire-livewire-4.0`, never on the branch you are on. Without `--pull-request`, Orchard creates it in your project folder, so projects with uncommitted changes are skipped. With `--pull-request`, it works in a separate copy, as described in [Pull requests](#pull-requests). Until you merge it, the dashboards show the upgrade as waiting.

If Composer can't upgrade a project, its error says why, for example that another package or your PHP version doesn't allow the new version. Orchard then goes back to the branch you were on and deletes the empty upgrade branch. If a check fails, the changes stay on the upgrade branch so you can look at them.

**Passing checks don't mean the upgrade is done.** New major versions can need changes to your code that tests don't cover. Read the package's upgrade guide before merging. For Laravel itself, [Laravel Shift](https://laravelshift.com) can make many of those changes for you.

`upgrade` works with Composer packages. For npm, run `npm install vite@latest` in each project: `orchard uses vite` lists them. It also accepts `--commit`, `--pull-request`, `--base`, `--check`, `--no-checks`, `--parallel` and `--json`, as `update` does.

## When a project is skipped

Orchard gives a reason for every project it skips:

| Reason | Meaning | What to do |
| :--- | :--- | :--- |
| `DIRTY_GIT` | The repository has uncommitted changes | Commit or stash them |
| `NOT_GIT_REPO` | The project is not in a git repository | Run `git init` and commit |
| `BRANCH_EXISTS` | The update branch exists but is not checked out | Check it out to continue on it, or delete it |
| `UNPUSHED_BASE` | `--pull-request` needs a checked out branch that is on the remote | Push the branch, or use `--base` |
| `NOT_INSTALLED` | The project doesn't have the package given with `--package` | Nothing |
| `NOT_VULNERABLE` | `--security` found no known vulnerabilities in the packages chosen | Nothing |
| `NO_PACKAGE_LOCK` | `--only=npm`, but the project has no `package-lock.json` | Nothing, or use npm in the project |
| `DRY_RUN` | The project would be updated | Run again without `--dry-run` |
| `Already allows …`, `Already requires …` | `upgrade`: the project's constraint already allows the new version | Nothing, or `orchard update --package=…` to install it |
| `Only another package requires it` | `upgrade`: the project doesn't require the package itself | Upgrade the package that requires it |

`DIRTY_GIT` is common after an earlier update, because that changed `composer.lock`. Commit or discard the change, or use `--commit` next time. `--pull-request` never skips a project for this.

Projects in the same repository are checked together, so uncommitted changes in one of them skip all of them, unless you use `--pull-request`.

## When an update fails

Orchard shows the error and continues with the other projects. The failed project is left as it is, so you can look at it. To go back to where you were, discard the changes with git and run `composer install`. With `--pull-request`, nothing needs undoing: the update ran in a copy, which is deleted.

| Reason | Meaning |
| :--- | :--- |
| `Composer exited with code …` | Composer could not update the project. Its error is shown below |
| `Composer blocks vulnerable versions` | `composer.json` allows only versions with known vulnerabilities. [See below](#when-composer-blocks-vulnerable-versions) |
| `Check failed: …` | The update worked, but a check did not succeed |
| `Timed out after …` | The update took longer than the [`timeout` setting](configuration.md) allows |
| `BRANCH_FAILED` | Git could not create the update branch, or the copy for a pull request. Often the network, or a `--base` branch that doesn't exist |
| `Not on the remote` | The project is not on the branch that the pull request is for. Push it first |
| `AUDIT_FAILED` | `--security` could not check the project |
| `Commit failed`, `Push failed`, `Pull request failed` | The update worked, but could not be published |

## When Composer blocks vulnerable versions

Recent versions of Composer refuse to install package versions with known vulnerabilities. That is a good thing, until `composer.json` allows no others. A Laravel 10 project is the usual case: Laravel 10 gets no security fixes anymore, so every version of it is blocked, and `composer update` fails for all packages.

Orchard names the packages that are blocked. You have three ways on:

| | What it does |
| :--- | :--- |
| `orchard update --security` | Updates the vulnerable packages that do have a fixed version, and leaves the blocked ones as they are |
| `orchard update --allow-vulnerable` | Installs the newest versions that `composer.json` allows, in the projects where Composer finds no others |
| A new major version | The real fix. See [`upgrade`](#to-a-new-major-version-upgrade), and [Laravel Shift](https://laravelshift.com) for Laravel itself |

**`--allow-vulnerable` doesn't make a project safe.** The newest allowed version often has fewer known vulnerabilities than the one you have, and Orchard counts them before and after the update so that you can judge. But some remain, so plan the new major version. Composer's block on known malware stays on if your Composer version has a separate setting for it, and your `composer.json` is not changed.

The guided update asks about this after the first attempt, and the answer is no unless you choose yes. There is no setting that turns it on permanently.

---

[← Checking your projects](checking-projects.md) · [All documentation](README.md) · [Configuration →](configuration.md)
