# Configuration

[Orchard](../README.md) › [Documentation](README.md) › Configuration

Orchard works without configuration. To save typing, put your defaults in a file named `.orchard.json` in your home directory. Most people only need this:

```json
{
  "base_path": "~/sites"
}
```

- [All settings](#all-settings)
- [Mistakes in the file](#mistakes-in-the-file)

## All settings

```json
{
  "base_path": "~/sites",
  "recursive": true,
  "exclude": ["old-app", "experiments"],
  "parallel": 4,
  "timeout": 300,
  "checks": ["php artisan test"],
  "npm": false,
  "auto_branch": false,
  "branch_prefix": "chore/deps-update"
}
```

| Setting | Meaning | Default | Option that overrides it |
| :--- | :--- | :--- | :--- |
| `base_path` | Directory with your projects. Absolute, or starting with `~/` | Current directory | `--path` |
| `recursive` | Look in all subdirectories, not only the first level | `false` | `--recursive` turns it on |
| `exclude` | Directory names of projects to ignore | `[]` | `--exclude` |
| `parallel` | Projects to update at the same time, up to twice your CPU cores | `2` | `--parallel` |
| `timeout` | Seconds allowed for each Composer or npm command and each check. `0` means no limit | `0` | – |
| `checks` | [Commands that must succeed](updating-projects.md#running-tests-after-each-update) after each update | `[]` | `--check`, `--no-checks` |
| `npm` | [Also update JavaScript packages](updating-projects.md#javascript-packages-too) with npm when `update` asks no questions. The guided update and `ui` always offer it | `false` | `--npm`, `--no-npm`, `--only` |
| `auto_branch` | Create a branch for each update | `false` | `--auto-branch` turns it on |
| `branch_prefix` | Start of the branch name. The date is added | `chore/orchard-update` | `--branch-prefix` |

Options on the command line win over the file. They replace lists rather than adding to them: `--exclude=demo` ignores only `demo`, whatever the file says.

## Mistakes in the file

Orchard stops with an error if the file is not valid JSON, has an unknown setting or a wrong value, or if `base_path` does not exist. A setting that is silently ignored could otherwise lead to updating the wrong projects.

---

[← Updating your projects](updating-projects.md) · [All documentation](README.md) · [Automation →](automation.md)
