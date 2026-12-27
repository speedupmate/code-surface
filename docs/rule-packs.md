# Rule packs

Paths in braces, such as `{code-surface-path}`, are placeholders for your own folders. The [README](../README.md#paths-used-in-this-document)
explains them.

A rule pack teaches the tool about more packages: which ones to check, how to read their own configuration files, which kinds of data, events and JavaScript objects they have, how
severe their changes are, where their upgrade notes are, and what a compat module covers. It is a folder with a
`pack.php` that returns a `CodeSurface\Pack\Pack`; only what the packages need is overridden (`src/Pack/Pack.php`).

- **Built in:**
  - Mage-OS (`src/Pack/MageOs/`): how the Mage-OS distribution maps to Magento.
  - Hyvä Theme (`src/Pack/HyvaTheme/`): its packages, and when a check adds the default theme.
  - Magewire (`src/Pack/Magewire/`): its package, the component reader and the severity rules of components.
- **Separate:** other extensions. The pack and the data of a commercial extension belong in a private repo. A pack can build
  on others, such as the Hyvä Theme and Magewire packs (`requires()`).

The pack interface may still change between releases.

## Install a rule pack

The steps are in the [README](../README.md#install-a-pack-created-by-others). In short: name the folders of the packs in
`{codebase-path}/var/code-surface/config.php`, or in `CODE_SURFACE_PACKS` (separated by colons; `none` turns off the
packs of `config.php`):

```php
<?php return ['packs' => ['{pack-path}']];
```

A pack is PHP code that runs with the tool, so only configure folders you trust. A pack or `config.php` that is writable by
others, or not owned by the current user, root or the owner of the codebase or the tool, is refused. The tool
runs a private copy of the verified pack. `config.php` is parsed as data and never executed.

When a known pack is not installed, everything else works: a check says which packages were not checked and why, and `doctor`
lists the pack as not installed. What only a pack knows is then missing, such as links to upgrade notes; the coverage of
Magewire changes is `unknown`.

Private indexes of several packs share one bare repo, named by `surfaces_repo_private` (default:
`<data folder>/shared/magento-surfaces/hyva-surfaces-private.git`). Their branches have different names, so all of them can
be fetched into it. If the default repo already exists, fetch further indexes into that one and leave the setting out.

## Create a rule pack

The example adds the package `acme/feed`, a private extension with tagged releases in Git.

**1. Create `{pack-path}/pack.php`:**

```php
<?php

declare(strict_types=1);

use CodeSurface\Pack\Pack;

return new class extends Pack {
    public function id(): string
    {
        return 'acme-feed';
    }

    public function label(): string
    {
        return 'Acme Feed';
    }

    public function packages(): array
    {
        return ['acme/feed' => ['sharing' => 'private', 'sources_branch' => 'acme-feed']];
    }

    public function checkable(): array
    {
        return ['acme/feed'];
    }
};
```

| Setting | Meaning |
|---|---|
| `sharing` | `private` or `public`: which kind of shared repo may hold the package |
| `sources_branch` | Prefix of its branches. Must be unique among all packs |
| `checkable()` | Packages that `check` compares when an extension requires them |

This is enough for PHP APIs, `di.xml`, events, layout, templates and everything else the tool reads by itself. Override more
methods of `Pack` for own configuration files or severity rules, or for problems in the extension itself (`extensionFindings()`, and `extensionFindingCoverage()` for what a compat module takes care of).
`compatModules()` names the compat module of a diff: with its sources at hand, a check then reads which methods that module handles in its own code.

**2. Enable it** as described above. Name the folder that holds the Git clone of `acme/feed`, and its releases can be compared
right away:

```sh
export CODE_SURFACE_CLONES={folder-with-git-clones}
php {code-surface-path}/bin/code-surface diff acme/feed 1.0.0 2.0.0 --shared-notes
```

**3. Build an index to share.** The first command collects the tagged releases, the second one writes the index with one
branch per release. The names of private repos must end in `-private.git`:

```sh
export CODE_SURFACE_CORE_REPO_PRIVATE={sources-path}/acme-sources-private.git
php {code-surface-path}/bin/code-surface sources add --package=acme/feed --from={clone-of-acme-feed}
php {code-surface-path}/bin/code-surface surfaces build --set=acme-feed --versions=all --repo={index-path}/acme-surfaces-private.git
```

**4. Publish** the pack and `acme-surfaces-private.git` in Git repositories your users can read. The index holds names and
signatures, no source code. `acme-sources-private.git` holds the source code of the package: keep it to yourself.

Repeat step 3 for each new release: existing branches are kept.
