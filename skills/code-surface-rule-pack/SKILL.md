---
name: code-surface-rule-pack
description: Creates, installs and maintains code-surface rule packs and private indexes. Use when an extension should be added to code-surface, when its releases should be indexed and shared with a team or customers, when a pack or index made by someone else should be installed, or when doctor reports a rule pack or private index problem.
---

# code-surface rule packs

A rule pack is a folder with a `pack.php` that tells code-surface which packages exist. An index is a bare Git repository with one branch per release, `surface/<prefix>-<version>`.

The complete steps and a working `pack.php` are in the documentation of the installed tool. The paths below are relative to its folder, `{code-surface-path}`, which can be anywhere: it is two folders above the real path of the folder of this `SKILL.md`. Otherwise see the command of the MCP server `code-surface`, or ask the user.

- `docs/rule-packs.md`: creating a pack, building and sharing its index
- `README.md`, "Install a pack created by others"
- `src/Pack/Pack.php`: every method a pack can override

Read `docs/rule-packs.md` before you start.

## Creating a pack

1. Collect the facts: composer name, a Git clone with a tag per release, and whether the package is private or public. Ask when the license does not make this clear. Use `private` when in doubt.
2. Write the smallest pack: `id()`, `label()`, `packages()` and `checkable()`. PHP APIs, `di.xml`, events, layout, templates, configuration and routes are read without further code.
3. Override more methods only for a concrete need, such as an own XML file. `src/Pack/Magewire/` is an example of a larger pack.
4. Ask where the pack should live if the user did not say. Enable it with its absolute path in `{codebase-path}/var/code-surface/config.php`. Keep the entries that are already there.
5. Run `doctor`. It must show `OK    rule pack <id>`.
6. Run `diff <package> <old> <new> --shared-notes` on two real releases and compare a few items with the actual Git diff.

## Building the index

Order: `sources add`, then `surfaces build`. Names of private repositories must end in `-private.git`.

- The sources repository contains the source code of the package. Never publish it.
- The index contains names and signatures only. Even so, ask before publishing the index of a private package.
- Do not push any repository unless the user asked for it.

## Installing a pack from others

- A pack is PHP code that runs with the tool. Show the user the repository address and look through the code before enabling it.
- All private indexes go into one bare repository. If `surfaces_repo_private` is set or the default one exists, fetch into that one instead of creating another.
- Fetch only `+refs/heads/surface/*:refs/heads/surface/*`, so the branches of other indexes are kept.

## Problems

| `doctor` or `check` says | Cause |
| --- | --- |
| `Others can write …: refusing to use it` | Run the `chmod go-w` command from the message |
| `… belongs to …: refusing to use it` | Wrong owner of the pack folder or `config.php` |
| `… of another generation (not used)` | The index was built with another version of the tool: update the tool, or ask the author for a new index |
| `Nothing to check` | `composer.json` of the extension does not require the package, or allows only one indexed version: set `--package`, `--from` and `--to` |
