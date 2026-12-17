# Configuration

[Orchard](../README.md) › [Documentation](README.md) › Configuration

Orchard works without a configuration file. It only needs to know where your projects are, and there is a command for that.

- [Where your projects are](#where-your-projects-are)
- [All settings](#all-settings)
- [Mistakes in the file](#mistakes-in-the-file)

## Where your projects are

The first time you run Orchard in a folder without projects, it looks at the folders that **Laravel Herd, Valet and Lerd** already use, and then at usual places such as `~/Sites`, `~/Code` and `~/Projects`. It shows what it found and asks whether to use it from now on.

You can also tell it yourself:

| Command | What it does |
| :--- | :--- |
| `orchard park` | Add the current folder |
| `orchard park ~/work ~/clients` | Add these folders |
| `orchard park --recursive` | Add it, and from now on look in all subfolders of every parked folder |
| `orchard parked` | Show the parked folders, and those of other tools that are not parked |
| `orchard unpark` | Remove the current folder from the list, or the ones you name. Your projects stay as they are |

Orchard looks in each folder and one level deeper, as Valet does.

If nobody can answer the question, as in a script or in the menu bar app, commands that only read use the folders they found. Commands that change projects, such as `orchard update`, never do: they only use folders that you parked or named with `--path`.

## All settings

Other defaults go in a file named `.orchard.json` in your home directory. `orchard park` creates it, and only changes `base_path` and, with `--recursive`, `recursive`.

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
| `base_path` | The folder with your projects, or a list such as `["~/sites", "~/clients"]`. Absolute, or starting with `~/`. Set by [`orchard park`](#where-your-projects-are) | Current directory | `--path` |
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
