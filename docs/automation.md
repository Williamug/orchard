# Automation

[Orchard](../README.md) › [Documentation](README.md) › Automation

- [Running without questions](#running-without-questions)
- [Exit codes](#exit-codes)
- [JSON output](#json-output)

## Running without questions

`orchard update` asks questions only if someone is there to answer. It asks nothing:
- with `--no-interaction` (`-n`), `--json` or `--dry-run`
- when its input or output is not a terminal, as in cron jobs
- when the `CI` environment variable is set

Use `-n` in scripts that you start yourself from a terminal. Otherwise they would be asked.

For example, this fixes known vulnerabilities and opens pull requests for the projects whose tests pass:

```bash
orchard update -n --security --check="php artisan test" --pull-request
```

## Exit codes

| Code | Meaning |
| :--- | :--- |
| `0` | Nothing failed. Projects may have been skipped |
| `1` | Something needs attention (see below) |
| `2` | Orchard could not start, because of an invalid configuration, path or combination of options |

Code `1` means one of these:
- An update or upgrade, a check, a commit or a pull request failed
- Vulnerabilities remain after `update --security`
- With `update --npm`, npm failed or could not fix every vulnerability
- `audit` found vulnerabilities in Composer or npm packages, or could not check a project. Projects that npm doesn't support, and computers without npm, don't count
- `check` found something new since the last check
- `self-update` failed

So `orchard audit` can fail a CI job on its own.

## JSON output

`scan`, `status`, `outdated`, `audit`, `uses`, `check`, `update` and `upgrade` accept `--json`. If the command cannot run, the output is `{"error": "…"}` and the exit code is `2`.

This lists the vulnerable projects with [jq](https://jqlang.org):

```bash
orchard audit --json | jq -r '.[] | select(.vulnerabilities != [] or (.npm.vulnerabilities // []) != []) | .project'
```

### `scan` and `status`

A list with one entry per project:

| Field | Meaning |
| :--- | :--- |
| `name`, `path` | Directory name and full path |
| `laravel_version` | Version in `composer.lock`, or `null` |
| `php_constraint` | PHP version required in `composer.json`, or `null` |
| `git_status` | `clean`, `dirty` or `NOT_GIT_REPO` |
| `composer` | Composer version. Only in `status` |
| `laravel_support`, `php_support` | Whether that version still gets fixes, or `null`. Only in `status` |
| `last_commit` | Date of the last commit in the project, such as `2026-12-02T14:21:16+03:00`, or `null` |
| `packages_updated` | Date of the last commit that changed `composer.lock` or `package-lock.json`, or `null` |
| `pending_updates` | Update branches that are not merged yet, newest first: `branch`, `date` and `pull_request` (its URL, or `null` if Orchard didn't open one) |
| `uncommitted_files` | The repository's uncommitted files: `path` (from the repository root) and `state` (`changed`, `new`, `deleted` or `conflict`). `null` outside git |

`laravel_support` and `php_support` contain:

| Field | Meaning |
| :--- | :--- |
| `version` | Release, such as `12` or `8.2` |
| `state` | `supported` (bug and security fixes), `security` (security fixes only), `ended` (no fixes) or `unknown` (newer than Orchard's dates) |
| `until` | Date when the current support ends, or ended, such as `2027-02-24`. `null` if not known |
| `ends_soon` | `true` if security fixes end within 90 days |
| `basis` | For PHP: `config.platform.php`, or `lowest version allowed` by `require.php` |
| `summary` | The same in words |

To list projects on a Laravel version without security fixes:

```bash
orchard status --json | jq -r '.[] | select(.laravel_support.state == "ended") | .name'
```

### `outdated`

| Field | Meaning |
| :--- | :--- |
| `project`, `path` | Directory name and full path |
| `failed`, `error` | Whether the check failed, and why |
| `packages` | Outdated packages, as returned by `composer outdated` |

### `audit`

| Field | Meaning |
| :--- | :--- |
| `project`, `path` | Directory name and full path |
| `failed`, `error` | Whether the check failed, and why |
| `vulnerabilities` | Composer packages: list of `package`, `version`, `severity`, `title`, `id`, `affected_versions`, `link` |
| `abandoned` | List of `package`, `replacement` |
| `npm` | JavaScript packages: `checked`, `reason` (why not), `failed`, `error` and `vulnerabilities` as above. `null` if the project has no `package.json`, or if npm was not used |

npm's severity `moderate` is reported as `medium`, and `info` as `low`, so that both use the same words.

### `update`

The output has a `summary` with `updated`, `skipped`, `failed` and `total_time`, the `checks` that must succeed after each update, and a list of `projects`. With `--dry-run`, it says what an update would do, without changing anything:

| Field | Meaning |
| :--- | :--- |
| `name`, `path` | Directory name and full path |
| `status` | `success`, `skipped` or `failed` |
| `reason` | [Why it was skipped](updating-projects.md#when-a-project-is-skipped) or [failed](updating-projects.md#when-an-update-fails), or `null` |
| `error` | Error output, or `null` |
| `duration` | Seconds |
| `changes` | List of `name`, `from`, `to`, `direct`, `manager`. `from` is `null` for added packages, and `to` for removed ones. `manager` is `composer` or `npm` |
| `packages` | Packages that the update was limited to. Empty for full updates |
| `warning` | Packages that are still vulnerable after `--security`, or what npm could not do, or `null` |
| `branch` | Update branch, or `null` |
| `commit` | Short hash of the commit, or `null` |
| `other_files` | Committed files other than `composer.lock` |
| `pull_request` | URL of the pull request, or `null` |
| `base` | Branch that the pull request is for, or `null` |
| `upgrade` | For `upgrade`: `package`, `from` and `to`, the constraints before and after. `null` for updates |

`upgrade` gives the same output. Its skipped projects have reasons such as `Already allows v4.4.13`.

### `uses`

One object, with `package`, `manager` (`composer` or `npm`), `latest` (or `null` if it couldn't be found), and a list of `projects`, oldest version first:

| Field | Meaning |
| :--- | :--- |
| `project`, `path` | Directory name and full path |
| `manager` | `composer` or `npm` |
| `constraint` | As required in `composer.json` or `package.json`, or `null` if only another package requires it |
| `installed` | Version in the lock file, or `null` without one |
| `dev` | `true` for a development package |
| `direct` | `true` if the project requires it itself |
| `standing` | `latest`, `update` (the constraint allows a newer version), `pinned` (it doesn't), `upgrade` (a new major version), or `null` if a version is unknown |

### `check`

One object:

| Field | Meaning |
| :--- | :--- |
| `checked_at` | When the check ran |
| `first_check` | `true` the first time, when nothing is reported as new |
| `projects`, `with_problems` | How many projects were checked, and how many have known problems |
| `not_checked` | Projects that could not be checked, for example without a network |
| `alerts` | One entry per project with something new: `project`, `path`, `severity` (the most severe new vulnerability, or `null`) and `problems`, a list of sentences |
| `notified` | Whether a notification was shown |
| `format` | `1`. It goes up if the output changes in a way that breaks scripts |
| `problems` | Every project with known problems, new or not, most severe first: `name`, `path`, `severity` (its most severe vulnerability, or `null`) and `problems`. Each problem has `type` (`vulnerability` or `support`), `text`, `severity`, and for vulnerabilities `manager` (`composer` or `npm`) and `package` |

`orchard check --last --json` shows what the last check found, without checking again: `format`, `checked_at` (`null` before the first check), `projects`, `with_problems` and `problems`. Projects that no longer exist are left out.


---

[← Configuration](configuration.md) · [All documentation](README.md) · [Contributing →](../CONTRIBUTING.md)
