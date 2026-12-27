<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="./assets/code-surface-dark.svg">
    <img alt="code-surface" src="./assets/code-surface-light.svg" width="380">
  </picture>
</p>

<p align="center">API change analysis for Magento, Mage-OS, Hyvä Theme and Magewire releases, matched against your own code.</p>

<p align="center"><strong>Magento 2.4.9 introduces 383 breaking changes since 2.4.8-p5. Find the ones that affect you before you upgrade.</strong></p>

<details>
<summary><strong>Example: an extension using two constants removed in 2.4.9</strong></summary>

```text
$ php {code-surface-path}/bin/code-surface check {extension-path}

Magento core 2.4.8-p5..2.4.9 (backward): checked (--no-core to skip)
magento/module-catalog 2.4.8-p5..2.4.9: 2 findings (breaking 2, possibly-breaking 0) — …/check.md
```

Findings link the affected line to the upstream change:

```text
## breaking (2)

- `src/Model/Links.php:8` (const, call) → `const:Magento\Catalog\Ui\DataProvider\Product\Listing\Collector\Url::KEY_ADD_TO_CART_URL` removed
- `src/Model/Links.php:8` (const, call) → `const:Magento\Catalog\Ui\DataProvider\Product\Listing\Collector\Url::KEY_URL` removed
```

</details>

## What it does

- Gives AI agents exact knowledge of release changes through an MCP server.
- Checks extensions and themes against the changes across releases and reports affected usages.
- Rates each change as breaking, possibly breaking or additive, based on how your code uses it: call, override or reference.
- Answers what a version contains without downloading it: class, signature, event, layout block, template, database table or column, REST endpoint, cron job, with file and line.
- Finds which of your own codebases use something, from one index with a branch per codebase.
- Covers PHP APIs, `di.xml`, events, layout XML, templates, database schema, system configuration, routes, REST and GraphQL, cron jobs, permissions, message queues, JavaScript events and Magewire components.
- Detects template overrides and changes.
- Shows what your extensions need to update to be compatible.

This is based on static analysis and does not need a database or a working installation, access to the codebase is enough.

## Get started

Requirements:

- A Magento or Mage-OS installation, or only its codebase (see [below](#codebase-without-an-installation)).
- PHP CLI 8.4.1 or newer with `dom`, `json`, `libxml` and `tokenizer`. This is independent of the PHP version Magento runs on.
- Git and Composer.
- About 100 MB of disk space for the release data.

### Paths used in this document

Every path in braces is a placeholder. code-surface requires no particular folder, so replace them with your own absolute paths:

| Placeholder | Meaning | Example |
| --- | --- | --- |
| `{codebase-path}` | Your Magento or Mage-OS codebase | `/var/www/magento` |
| `{code-surface-path}` | Where you install code-surface, inside or outside the codebase | `/var/www/magento/tools/code-surface` |
| `{extension-path}` | The extension to check, inside the codebase | `/var/www/magento/extensions/acme-feed` |
| `{theme-path}` | The theme to check, inside the codebase | `/var/www/magento/app/design/frontend/Acme/default` |
| `{pack-path}` | Where you install a [rule pack](#rule-packs-and-private-indexes) | `/var/www/magento/tools/code-surface-acme` |

Run the commands from `{codebase-path}`. If code-surface is installed outside the codebase, also set `CODE_SURFACE_APP_ROOT={codebase-path}`.

### 1. Installation

```bash
git clone https://github.com/speedupmate/code-surface.git {code-surface-path}
composer install --no-dev --working-dir={code-surface-path}
```

code-surface manages its own dependencies and is not added to the project's `composer.json`.

### 2. Download the release data

```bash
git clone --bare https://github.com/speedupmate/magento-surfaces.git \
  {code-surface-path}/var/shared/magento-surfaces/magento-surfaces.git
```

The data is a prebuilt index of each release: class and method signatures, events, layout elements, configuration and so on. It contains codebase indexes only, no source code.

| Package | Releases |
| --- | --- |
| Magento Open Source | 2.4.6 to 2.4.9, including security patches |
| Mage-OS | 1.0.0 to 4.2.0 |
| Hyvä Theme | Default theme, theme module and supporting packages |
| Magewire | 1.0.0 to 3.8.1 |

Verify the setup:

```bash
php {code-surface-path}/bin/code-surface doctor
```

`doctor` ends with `OK` when everything is in place. `FAIL` lines include the fix, `WARN` lines are informational.

### 3. Check an extension or theme

```bash
php {code-surface-path}/bin/code-surface check {extension-path}
php {code-surface-path}/bin/code-surface check {theme-path}
```

Extensions are identified by `composer.json`, themes by `registration.php` and `theme.xml`. Each checked package gets a readable `check.md` and a machine-readable `check.json`; the command prints a summary and their paths.

A check also reports problems in the extension itself: a version constraint in `composer.json` that does not allow the new version or its PHP versions, and Magewire update hooks that rely on the arguments or the return value of Magewire 1.

When the sources are available, the report shows the code change behind each finding. A separate list, *Changed code to read*, names the functions that the extension overrides, intercepts or calls on its parent class and whose code changed while the signature did not. These are not counted as findings.

It also lists the deprecated classes, methods and JavaScript functions the extension uses, with the replacement when the package names one. They still work, so they are not counted as findings, unless the checked version range is the one that deprecates them.

By default, Magento core is checked from the installed release to the latest release of the same line. If the latest is already installed, the check covers the upgrade from the previous line instead.

### 4. Compare releases

```bash
# Two Magento releases
php {code-surface-path}/bin/code-surface compare 2.4.8-p5 2.4.9

# All changes in a single package
php {code-surface-path}/bin/code-surface compare 2.4.8-p5 2.4.9 --package=magento/module-catalog

# Magento against Mage-OS
php {code-surface-path}/bin/code-surface compare 2.4.9 mageos-4.2.0

# A Hyvä or Magewire package
php {code-surface-path}/bin/code-surface diff hyva-themes/magento2-theme-module 1.4.12 1.5.7 --shared-notes
```

### 5. Configure the MCP for your AI

Register the MCP server in Claude Code:

```bash
claude mcp add code-surface --env CODE_SURFACE_APP_ROOT={codebase-path} -- php {code-surface-path}/bin/code-surface mcp
```

The agent can then answer questions such as "what changed in Hyvä Theme between 1.4.12 and 1.5.7?" or "is my extension in {extension-path} ready for 2.4.9?" from release data instead of memory.

Any MCP client with stdio support can use the same command (Codex, Cursor etc.).

### 6. Add the skills

The MCP server gives an agent the tools, the [skills](skills) teach it when and how to use them:

| Skill | Use |
| --- | --- |
| [code-surface](skills/code-surface/SKILL.md) | Upgrades, extension and theme checks, release comparisons, verifying an API before writing code against it |
| [code-surface-rule-pack](skills/code-surface-rule-pack/SKILL.md) | Creating, indexing and installing rule packs |

For Claude Code, link them into the project. They are then updated together with code-surface:

```bash
mkdir -p .claude/skills
ln -s {code-surface-path}/skills/code-surface .claude/skills/code-surface
ln -s {code-surface-path}/skills/code-surface-rule-pack .claude/skills/code-surface-rule-pack
```

Other agents that support `SKILL.md` files can use the same folders.

### Useful options

Options for `check`:

| Option | Description |
| --- | --- |
| `--core-from 2.4.7 --core-to 2.4.9` | Magento release range. |
| `--no-core` | Skip Magento core and check Hyvä and Magewire packages only. |
| `--package hyva-themes/magento2-theme-module` | Limit the check to one package. Magento core is skipped. |
| `--from 1.4.12 --to 1.5.7` | Version range of that package. The default is the range the extension's `composer.json` allows. |
| `--range hyva-themes/magento2-theme-module:1.3.24..1.5.7` | Version range of one package; repeat it for more packages. Also for a package the extension uses without requiring it. |
| `--out {report-path}` | Report output folder. |

Run `list` for all commands and `<command> --help` for their options, or see the [reference](docs/reference.md).

### Codebase without an installation

A fresh checkout, for example in CI, has no `app/etc/env.php` and often no `vendor/`. Name the folder and the release range instead:

```bash
export CODE_SURFACE_APP_ROOT={codebase-path}
php {code-surface-path}/bin/code-surface check {extension-path} --core-from 2.4.8 --core-to 2.4.9
```

`--core-from` and `--core-to` are only needed without `vendor/`.

## Rule packs and private indexes

Magento, Mage-OS, Hyvä Theme and Magewire work out of the box. Any other extension, commercial or your own, is added with two parts:

- **Rule pack:** tells code-surface which packages exist and, if needed, how to read and rate them.
- **Index:** the prebuilt data of each release, usually in a private Git repository.

If a known rule pack is not installed, the report lists its packages as not checked.

### Install a pack created by others

The author provides one or two repository addresses. Replace the example addresses with those.

**1. Clone the rule pack.** It is PHP code that runs with the tool, so install packs only from sources you trust.

```bash
git clone --single-branch https://git.example.com/acme/code-surface-acme.git {pack-path}
chmod -R go-w {pack-path}
```

**2. Fetch the index.** All private indexes share one local repository. Run the last command once per index:

```bash
PRIVATE={code-surface-path}/var/shared/magento-surfaces/private.git
git init --bare "$PRIVATE"
git --git-dir="$PRIVATE" fetch https://git.example.com/acme/acme-surfaces-private.git '+refs/heads/surface/*:refs/heads/surface/*'
```

**3. Enable both** in `{codebase-path}/var/code-surface/config.php`:

```php
<?php return [
    'packs' => [
        '{pack-path}',
    ],
    'surfaces_repo_private' => '{code-surface-path}/var/shared/magento-surfaces/private.git',
];
```

```bash
chmod go-w {codebase-path}/var/code-surface/config.php
```

**4. Verify.** `doctor` lists the rule pack and the number of indexed releases:

```bash
php {code-surface-path}/bin/code-surface doctor
```

To update, pull the rule pack and repeat the `fetch` command.

### Index your codebase or your extensions

A minimal rule pack is a single PHP file that names your packages. With it, code-surface reads the tagged releases from a Git clone, and can export them as an index to share with your team or your customers. See [creating a rule pack](docs/rule-packs.md#create-a-rule-pack) for the complete steps.

### Index whole codebases

With many private extensions, themes or projects, one question is often "which of them use this?". For that, code-surface can index each codebase into one private Git repository, on the branch `surface/<codebase>`. Whoever has that repository can search all of them without having any of the code:

```bash
# once per codebase, and again after changes; {codebase-repository} is a Git checkout or bare repository
php {code-surface-path}/bin/code-surface codebase index {codebase-repository}

# all codebases that use or declare something
php {code-surface-path}/bin/code-surface codebase find LockManagerInterface
```

The index contains names, signatures and file positions, no source code. It still names private classes, so it is only written into a repository whose name ends in `private`. By default this is `surfaces_repo_private`. Codebases of another owner can go into a repository of their own (`--repo`); a search reads all private repositories in the folder of `surfaces_repo_private`. AI agents use the MCP tool `search_codebases`. See the [reference](docs/reference.md#indexes-of-codebases).

## Limitations

| Not covered | Reason |
| --- | --- |
| Adobe Commerce packages | Proprietary. Those used by the extension are listed in the report. |
| Magento Page Builder and AWS S3 modules | Their license does not allow them in the shared data. |
| Behavior changes behind an unchanged signature | The index records APIs, not implementations. |
| Method calls on untyped variables | The receiver cannot be resolved statically. The report lists these calls separately. |

## How it works under the hood

code-surface is written in PHP and parses the code it analyzes without executing it.

1. **Index.** The public surface of every release is extracted into a structured index: everything another module can call, extend, observe or override. The downloaded data contains these indexes. The point is to make those indexes distributable and reusable for AI agents across all your projects.
2. **Diff.** Two indexes are compared, and every difference is rated by a documented [rule set](docs/diff-rules.md).
3. **Match.** Your code is parsed for usages of the indexed packages. Method calls are resolved through return types and inheritance, then matched against the diff.

## Debugging

`doctor` is the place to start. It prints every resolved path, the origin of each setting and the releases the data covers.

<details>
<summary>Common messages</summary>

| Message | Solution |
| --- | --- |
| `Others can write …: refusing to use it` | Run the `chmod go-w` command included in the message. |
| `… belongs to …: refusing to use it` | File ownership does not match the installation. Correct the owner of the reported path. |
| `config.php is not read, because the application was only found through the current folder` | code-surface is located outside the codebase. Set `CODE_SURFACE_APP_ROOT={codebase-path}`. |
| `A diff already exists in …` | The diff has been built before. Use `--shared-notes` to print it. |
| `notes … missing` in `doctor` | Upgrade notes are optional. No action needed. |

</details>

<details>
<summary>Updating</summary>

```bash
git -C {code-surface-path} pull
composer install --no-dev --working-dir={code-surface-path}
```

Fetch the data of new releases:

```bash
git --git-dir={code-surface-path}/var/shared/magento-surfaces/magento-surfaces.git \
  fetch origin '+refs/heads/*:refs/heads/*'
```

</details>

<details>
<summary>Uninstalling</summary>

Delete `{code-surface-path}` and, if present, `{codebase-path}/var/code-surface`. This includes the reports in `{code-surface-path}/var/checks`. Remove the MCP server with `claude mcp remove code-surface` and the links in `.claude/skills`.

</details>

## Documentation

| Document | Read it to |
| --- | --- |
| [Reference](docs/reference.md) | Look up every command, the MCP tools, file locations and package sources |
| [Rule packs](docs/rule-packs.md) | Install a pack, create one for your own extensions, and share its index |
| [Diff rules](docs/diff-rules.md) | See how each type of change is rated, and why it is breaking or not |
| [Report format](docs/check-report-format.md) | Process `check.json` in CI, a dashboard or your own tools |
| [Skills](skills) | Teach an AI agent to use code-surface |
| [Toolset](toolset/README.md) | Build a read-only release for several installations and maintain the shared data |
| [Attach steps](toolset/attach-steps.md) | Connect an installation to shared data on the same host |

## Development

Source code is under `src/`. To check changes locally:

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpstan --memory-limit=2G
```

## License and copyright

Copyright © 2026 Anton Siniorg.

code-surface is released under the [MIT License](LICENSE). Use it, improve it, and share it.

The license covers the tool only. The indexed packages remain under the licenses of their vendors.
