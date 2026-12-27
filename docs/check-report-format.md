# Check Report Format (check.json)

What a user interface can rely on when it shows check reports: how to list them, and every field of `check.json`.

## Where the Data Comes From

1. **List the reports** with the MCP tool `list_checks`. The same list comes from the CLI: `bin/code-surface checks --json`. Don't scan folders: the reports path is per instance and configurable.
   - Arguments: `extension` (path relative to the application root), `package`, `offset`, `limit`.
   - Answer: `reports_dir`, `total`, and `items[]`, each with `extension` (`name`, `path`, `commit`), `package`, `from`, `to`, `format_version`, `report` (the check.json path), `checked_at` (UTC, file mtime), `counts`, `stale` and `stale_reason` (`diff-changed`, `diff-missing` or null).
   - Sorted by extension path, package, then range in version order.
2. **Read one report** at `report` (a check.json path from `list_checks`), directly. Alternatively, call `check_extension`, which returns the same findings in a paged form.
3. **Re-run** with `check_extension` (`path`, optional `package`, `from`, `to`; short versions such as `1.3` are allowed). Then list again.

Scope comes from the chat or project, never from tool input. Map the project's repositories to paths inside the instance's application root; the server refuses other paths.

## check.json (`format_version: 1`)

One file per extension, package and range: `<reports>/<extension name>/<package>/<from>..<to>/check.json`, with `check.md` beside it (a human-readable copy).

| Field | Type | Panel use |
|---|---|---|
| `format_version` | int | Must be 1. Show "unsupported report" otherwise. |
| `extension.name`, `extension.path`, `extension.commit` | string, string, string or null | Row title; path relative to the application root; the commit the report was made at (compare with the repository HEAD to flag "extension changed since"). |
| `source.kind`, `source.newest_tag`, `source.lines`, `source.behind_remote`, `source.remote_checked_at` | string; string or null; object line → `{local, remote}`; bool or null; string or null | Where the versions came from (`clone`, `public`, or `sources-repo` when the instance has no clone and reads the shared sources repo, or `surfaces-repo` when it has neither and reads the ready-made data), and the overall newest tag. For the major.minor lines of the range's ends (e.g. `1.3`, `3.0`): the newest local tag next to the remote's newest, from the last `doctor`/`clones list` (null when unknown). Ranges start and end at these tags, so show a warning when `behind_remote` is true. |
| `package`, `from`, `to` | string | Column or section: "Hyvä Theme 1.4.12 → 1.5.7". |
| `diff_sha256` | string | Not shown. `list_checks` compares it to decide `stale`. |
| `counts.findings` | int | Badge. |
| `counts.by_severity.{breaking, possibly-breaking, additive}` | int | Badge colours: breaking red, possibly-breaking amber, additive grey. |
| `counts.by_verdict.{covered, not-covered, unknown, none}` | int | Compat layer summary. `none` means the range has no compat layer (no Magewire major change). |
| `counts.usages`, `counts.unmatched_usages` | int | Footnote: how many usages of the package the extension has, and how many matched no changed item. |
| `counts.extension_findings` | int, optional | Badge of its own: problems in the extension itself. Not part of `counts.findings` or `counts.by_severity`. |
| `extension_findings[]` | list, optional | Problems in the extension itself (see below). Left out when there are none. |
| `counts.deprecated_uses` | int, optional | Badge of its own, grey: deprecated items the extension uses. Not part of `counts.findings`. |
| `deprecated_uses[]` | list, optional | Deprecated items the extension uses (see below). Left out when there are none. |
| `findings[]` | list | Table, one row per finding (see below). |
| `notes[]` | list | "Vendor notes that name something this extension uses": `file`, `anchor`, `line`, `spans`, `section_verdict`. Link as below. |

`unmatched` (optional, so older reports lack it) describes the extension's usages that no checked package resolved, counted once for the whole check run:

| Field | Type | Panel use |
|---|---|---|
| `unmatched.total` | int | "N usages not covered by this check". |
| `unmatched.groups` | object group → count | Breakdown. Groups: `magento-core`, `own`, `php`, `js-library`, `route`, `vendor:<namespace or module>`, `name:<kind>` (origin unknown), `structural` (a checked package's class that didn't resolve: a tool gap), `mixed-return` (a call on a value with no static type, e.g. `$observer->getData('config')->…`; not a tool gap), `hyva-unchecked:<package>` (a Hyvä package this check didn't include). Show `structural` and `hyva-unchecked:*` as warnings, `mixed-return` as information. |
| `unmatched.reasons` | object reason → count | Why the `structural` and `mixed-return` usages didn't resolve: `package-not-in-run`, `mixed-return`, `generated-class`, `member-not-found`, `class-not-found`. Optional (older reports lack it). |
| `unmatched.checked_packages` | list | The packages of the run. |
| `unmatched.untyped_calls` | int | Method calls whose receiver type the tool couldn't determine (not in `total`). |
| `unmatched.untyped_list[]` | list of `file`, `line`, `method`, `receiver` (variable, property, method-call, …) | Where those calls are; the MCP answer gives the first 20 as `untyped_first`. |
| `unmatched.actionable[]` | list of `group`, `how`, `target`, `file`, `line`; for `structural` and `mixed-return` also `reason`, `stopped_at` (the method a chain couldn't call, or null), `needs` (classes no snapshot of the run has) | The `structural`, `mixed-return` and `hyva-unchecked:*` usages, with locations. |

`counts.unmatched_usages` keeps its old per-package meaning (it also counts usages of the run's other packages); prefer `unmatched.total`.

`core` (only in Magento core reports, which exist only when a check ran core: by default, unless `core: false` or a package filter, and only when the core range is not empty):

| Field | Type | Panel use |
|---|---|---|
| `core.range_reason` | string | "installed 2.4.8 -> 2.4.8-p5 (newest release of the 2.4.8 line, security releases included)". |
| `core.package_from`, `core.package_to` | string | The package's own versions in those releases (`101.2.8` -> `101.2.9`); `from`/`to` hold the product releases. |
| `core.verified_from`, `core.verified_to` | string | `vendor@<release>` when this instance verified the installed release's package against its `vendor/` copy (from `core-verification.json`; since b9 snapshots carry no verification, so a shared core store and local builds give the same reports), else `unverified`. |
| `core.vendor` | string, optional | Set when the installed release's package differs from the release: "installed version differs from the release (installed X, release Y)" (separately versioned service packages) or "patched vendor (same version as the release, but the code differs)". The check used the release's code; show it as a note on that module. The MCP answer lists them as `core.vendor_notes`. |

The MCP answer of `check_extension` has a `core` block:
- When core ran: `ran: true`, `direction`, `source` (`shared`: every core snapshot came from the shared core store; `local`: from this instance's store; `mixed`), plus the module summary below. `direction` is `forward` (installed → newest of its line), `backward` (on the newest release of its line: newest release of the previous line → installed) or `override` (`core_from`/`core_to`).
- When core didn't run: `ran: false`, `reason`, and `warm` when the store lacks core packages. Show the reason; MCP never builds core, and `bin/code-surface warm` builds it.
- `commerce_skipped` and `commerce_note` (optional, Adobe Commerce installations): Commerce packages the extension uses that were not checked; core checks cover open-source packages only. Show them as a note.
- `skipped` (optional): packages not checked, with the reason. Today: the default theme when its clone lacks the theme line of the check's era (a shallow clone), and packages whose rule pack is not installed.
- `newer_release` (optional): package → sentence, for required packages whose newest release the extension's `composer.json` does not allow. The default range ends before that release; name it in `to` to check against it.
- `busy` (optional) lists packages skipped because another process was building them.

When core ran, every report of the run also has:

| Field | Type | Panel use |
|---|---|---|
| `added_for_chains[]` | list of `package`, `round`, `usages`, `classes` | Core packages the check added because a call chain or an inherited member needed one of `classes` (e.g. `magento/framework.model` for `AbstractModel` behind `Quote::getId()`). They are checked like the others; mark their rows "added for chains". The MCP answer lists them as `core.added_for_chains` and flags their `summary` rows. |
| `chain_expansion` | `rounds`, `max_rounds`, `max_packages`, `cap_hit` (null, `rounds` or `packages`), `unresolved` (classes) | When `cap_hit` is set, show a warning naming `unresolved`: those chains stay unchecked (settings `chain_rounds`, `chain_packages`). |

Core reports are separate check.json files per module or framework part (`magento/module-quote`, `magento/framework.app`). Group them under one "Magento core" section per extension, and show breaking and possibly-breaking first (the MCP answer does the same by default).

`findings[]` entries:

| Field | Panel use |
|---|---|
| `usage.file`, `usage.line` | Link into the repository: `src/view/frontend/layout/default.xml:15`. |
| `usage.how`, `usage.usage`, `usage.kind`, `usage.key`, `usage.package` | What the extension does: `how` such as `extends`, `inherited-call`, `inherited-property`, `layout-reference`, `observer`, `overrides-method`, `template-override` (a theme's copy of a template; `item` is the original); `usage` one of `call`, `override`, `reference`, `listen`, `render`. Show as-is; new values can appear. |
| `item.kind`, `item.key` | What changed in the package, for example `layout` and `element:frontend/default/referenceContainer:magewire.plugin.scripts`. |
| `change` | `added`, `removed` or `changed`. |
| `severity` | `breaking`, `possibly-breaking` or `additive`. Sort rows by this first. |
| `severity_reason` | string or null | Why this use is rated differently from the diff, or which part of the change causes the problem. A diff knows one package; the check also knows the extension's own code and the new versions of all checked packages. Examples: a removed method the class still inherits, an override that PHP accepts or refuses next to the new signature, a plugin on a method that is no longer public, a layout element another package declares. Show it next to the finding. |
| `rules[]` | Rule ids, for example `layout.element.removed`. Tooltip. |
| `coverage_unresolved_hint` (report level, optional) | What would resolve it: fetch the missing tags, or, when the clone already has every tag of its own remote (a fork), point it at the named upstream. Show it with the warning. |
| `coverage_unresolved` (report level, optional) | Why no compat layer could be resolved, e.g. "No magewirephp/magewire version satisfies ~3.8.0 together with acme/compat 1.0.2" (a clone missing tags). All verdicts of that report are then `unknown` (`coverage.compat-unresolved`). Show it as a warning. |
| `coverage` (object or null) with `verdict`, `provider`, `reason` | Whether the compat layer (the compat module a rule pack knows, plus Magewire's own compat code) covers the change: `covered`, `not-covered` or `unknown`. `provider` is the package that covers it; `reason` is a short id. `null` when the range has no compat layer (counted as `none`). |
| `docs[]` | Vendor note references, each with `file`, `anchor` and `line`. Link to the published Hyvä docs page and anchor. |
| `handled_by` (optional) | `package`, `version`, `path`, `line`: a compat module takes care of this method in its own code. The finding is then `possibly-breaking` and `coverage` is `unknown` (`coverage.module-code`): it depends on whether the module is installed, and reading that code tells whether it is enough. |
| `via` | How the usage was matched: `key` (direct), or `class-removed` (the usage's class is gone, so the finding is the removed class). Shown as a detail. |

`extension_findings[]` entries are problems a version brings that no changed item of a package shows. Sort them by `severity` as well, and show them above `findings[]`:

| Field | Panel use |
|---|---|
| `rule` | Rule id. Tooltip. |
| `severity` | `breaking` or `possibly-breaking`. |
| `file`, `line` | Link into the repository. |
| `message` | What is wrong, in one or two sentences. |
| `fix` | What to do; can be null. |
| `coverage` | Optional: `verdict` (`covered` or `not-covered`), `provider` and `reason`, when a rule pack knows whether its compat module takes care of it. The severity stays as it is: a covered finding only counts once the compat module is removed. |
| `details` | Object of the names and version constraints in the message, for tools. Never code. |

Each is in one report of the check run only. The rules:

| Rule | Severity | Meaning |
|---|---|---|
| `extension.require.excludes-target` | breaking | `composer.json` requires the package with a constraint that does not allow the to-version. |
| `extension.require.conflicts-with-target` | breaking | The extension and the to-version require the same package, and no version fits both constraints. |
| `extension.require.php-excluded` | breaking | No PHP version fits both the extension and the to-version. |
| `extension.require.php-partly` | possibly-breaking | The to-version runs on a PHP version the extension does not allow. |
| `extension.require.unreadable` | possibly-breaking | The constraint is not a valid Composer constraint, so it was not compared. |
| `extension.php.implicitly-nullable` | breaking or possibly-breaking | A parameter has `= null` and a type without null. PHP 8.4 reports that as deprecated and Magento turns the report into an exception. Breaking when the to-version runs on PHP 8.4 and later only. |
| `extension.library.not-installed` | possibly-breaking | The extension loads a class of a PHP library that the from-release of Magento installs and the to-release does not, and `composer.json` does not require it. Not reported for types, `catch`, `instanceof`, or a class the file tests with `class_exists()`. Needs the sources of both releases. |
| `magewire.hook.return-ignored` | possibly-breaking | From Magewire 1 to 3: an `updating` or `updated` hook, or an around or after plugin on one, can return another value than it was given and does not assign it to the property. Magewire 1 assigns the returned value, Magewire 3 ignores it. |
| `magewire.hook.arguments-changed` | possibly-breaking | From Magewire 1 to 3: an update hook, or a plugin on one, uses an argument that is another one now. Magewire 1 calls `updating` and `updated` with the value and the property, Magewire 3 with the property and the value. For hooks of one property, such as `updatedCity`, the second argument is no longer the name of the property but null, or the rest of the path of a nested property. `details.argument` is `order` or `name`. Not reported: hooks that only return the value or hand their arguments on, and the order in components with `#[HandleBackwardsCompatibility]`. |
| `magewire.layout.array-argument` | breaking | From Magewire 1 to 3: a layout file gives the `magewire` argument as an array of `type` and values. Magewire 3 only accepts a component object. |

Constraints in `require-dev`, constraints on a branch (`dev-main`) and packages the release does not contain are not compared.

`code[]` and `code_to_read[]` are there when the sources of both versions can be read (the sources repository or a Git clone). `code[]` has one entry for each function or template of a `breaking` or `possibly-breaking` finding. `code_to_read[]` has the functions that the extension overrides, intercepts or calls on its parent class and whose code changed while the signature did not; for an interface the extension implements, the functions that call the implementation. They have no severity: show them as a reading list below `findings[]`. A change of comments or white space only is left out.

| Field | Panel use |
|---|---|
| `key` | The function or template, as in `findings[].item`. |
| `from`, `to` | `package`, `version`, `path` and `line` on each side; null when that side does not have it. |
| `diff` | The change as a unified diff without file names, at most 60 lines. `cut` is true when there is more. |
| `uses` | Only in `code_to_read[]`: places in the extension, as `file:line`. |
| `calls` | Only in `code_to_read[]`, optional: the method of the extension's implementation that this function calls. |

`code_missing` (report level, optional) says which sources could not be read. Nothing is known about changed code then.

`deprecated_uses[]` entries are items of the package that the to-version marks as deprecated and that the extension uses. They still work, also when the package deprecated them long before the range. Show them below `findings[]`:

| Field | Panel use |
|---|---|
| `kind`, `key` | The deprecated item, as in `findings[].item`. |
| `note` | What the package says about it, often with the replacement; can be empty. |
| `new` | `true` when the from-version had not deprecated it yet. `findings[]` then has it too. |
| `places[]` | Where the extension uses it: `file`, `line` and `how`. |

The MCP answer of `check_extension` has one `deprecated_uses` block for the whole run: `total` and the first 20 `items` (new ones first, then the most used), each with `package`, `key`, `note`, `new`, `count` and the first three places in `at`.

## Links to Vendor Notes

`file` is a path in the hyva-docs repository, for example `docs/hyva-themes/upgrading/upgrading-to-1.4.0.md`. `anchor` is the published heading anchor. Build the URL with the published docs site's base and path mapping, followed by `#<anchor>`. Never copy note text into the panel: show the heading and the link only. Notes are licensed vendor content, and the tool never stores their text either.

## Rules

- Unknown fields are ignored and unknown enum values are shown as-is.
- A `format_version` other than 1 is shown as unsupported, not guessed.
- No Hyvä code or note text is shown. Reports hold only keys, locations and anchors.
- Reports describe one instance's extensions and are never shared across instances.
- `stale: true` from `list_checks` means: show the report greyed out with a "re-run" action.
