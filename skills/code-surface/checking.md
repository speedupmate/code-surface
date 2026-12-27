# Checking an extension or theme, planning an upgrade

Part of the skill `code-surface`. Paths in braces are placeholders.

## The check

1. Call `check_extension` with `path`, the folder of the extension or theme relative to the root of the codebase. Extensions are found by their `composer.json`, themes by `theme.xml` and `registration.php`; do not guess the folder.
   - Magento core: the default range is the installed release to the newest of its line, or the upgrade from the previous line if the newest is installed. Set `core_from` and `core_to` for a planned upgrade.
   - Hyvä and Magewire packages: the default range is what the extension's `composer.json` allows. To test a version it does not allow yet, set `package`, `from` and `to`. For several packages in one check, or a package the extension uses without requiring it, set `ranges`, for example `["hyva-themes/magento2-theme-module:1.3.24..1.5.7"]`.
2. Read these fields before you draw a conclusion:

   | Field | Meaning |
   | --- | --- |
   | `summary` | Findings per package and the range that was checked |
   | `checks[].items`, `core.modules` | The findings: `at` is the file and line, `key` what changed, `severity` the rating for this usage |
   | `checks[].extension_findings`, `core.modules[].extension_findings` | Problems in the extension itself: a version constraint in `composer.json` that does not allow the to-version or its PHP versions, or code that relies on behaviour the to-version dropped. `fix` says what to do; `coverage`, when set, whether a compat module takes care of it until it is removed |
   | `code_to_read` | Not findings: functions the extension overrides, intercepts or calls on its parent class, whose code changed behind the same signature. `report` names the file with the change of each. Read them all: there are few |
   | `deprecated_uses` | Deprecated classes, methods and JavaScript functions the extension uses, with the package's own note on what to use instead. They still work: replace them when you change that code anyway, not as part of an upgrade fix |
   | `newer_release` | The newest release of a package that `composer.json` does not allow. The default range ends before it: check again with `package`, `from` and `to` |
   | `core.ran`, `core.reason` | Whether Magento core was checked, and why not |
   | `skipped`, `busy` | Packages that were not checked |
   | `core.severities` | Core findings list only breaking and possibly-breaking ones, unless `core_severity` is `all` |
   | `unmatched` | Usages no checked package resolved. `actionable` ones and `untyped_calls` need a manual look. Groups named `name:<kind>`, such as `name:event`, are names whose package is unknown: search each with `get_surface` without `package`, for example `version: "2.4.9"`, `query: "dispatch: sales_order_place_after"`, for every event under `name:event` |
   | `added_for_chains` | A package that was added because a call chain or a parent class leads into it |

3. Page through long lists with `offset` and `limit` (core: `core_offset`, `core_limit`). Do not report from the first page only.
4. Open the reported file and line in the extension, and judge each finding before you propose a fix:
   - `severity_reason` says why this use is affected or not. The section *The code behind the findings* of the report (`report`) shows the function before and after. If it is missing, call `get_surface` for the key in both versions to compare the signatures.
   - A finding "handled by the module …" names the place in a compat module that takes care of it. Check that the module is installed and read that place.
   - An override can already fit. If the parent gained a return type that the override declares, nothing has to change.
   - A `composer.json` constraint is changed last, after the code works with the new version. Never widen it only to make the finding disappear.
   - For a removed constant, `value=` in the old version is the value to keep.

The check writes its reports (`check.md`, `check.json`) to the data folder of code-surface. It never changes the extension.

Apart from `extension_findings`, it compares the extension with other packages only. It does not notice other mistakes inside the extension, such as an observer class named in `events.xml` that does not exist.

Severity depends on the usage: the same change can be additive for a caller and breaking for a class that overrides the method.

| Severity | What to do |
| --- | --- |
| `breaking` | Fix before the upgrade |
| `possibly-breaking` | Read both versions and decide |
| `additive` | No action |

## Deep dive: changes behind unchanged signatures

The index compares signatures, wiring and names. A method whose body changed while its signature stayed the same gives no finding. With the sources at hand, `code_to_read` lists those the extension overrides, intercepts or calls on its parent class; start with them. Templates, JavaScript, events and code the extension only calls are not in that list. Most of these changes do not affect an extension, but some do: a new guard in a core controller that an extension's plugins wrap, or a deprecated JavaScript API in templates the extension ships. After the check, do a deep dive on the extension's hot spots, also when the check is clean.

1. **List the hot spots.** These are the core and Hyvä code the extension hooks into, not everything it uses:
   - plugin targets: `<type name="…">` with `<plugin>` in every `etc/**/di.xml`, and the methods the plugin class intercepts (`before`, `after`, `around` + method name);
   - preferences (`<preference for="…" type="…">`) and classes the extension extends;
   - observed events (`etc/**/events.xml`): find where the event is dispatched;
   - overridden templates and layout handles it references;
   - every class and method named in a finding of the check, also `additive` ones;
   - JavaScript APIs its templates call, such as `Magewire.*`.
2. **Read both versions of each hot spot's file**, not only the signature. Where to get them, in this order:
   - the sources repo of code-surface, if `doctor` lists one: one branch per release, `magento-<version>`, `mageos-<version>` and `<package-prefix>-<tag>`, read with `git --git-dir={sources-repo} diff <from-branch>:vendor/<package>/<path> <to-branch>:vendor/<package>/<path>`. Mage-OS packages are under `vendor/mage-os/`. Add `-c safe.directory='*'` if git refuses the repo;
   - a Git clone of the package: `git -C {clone} diff <from-tag> <to-tag> -- <path>`;
   - `vendor/` for the installed side only. If there is nothing to read the other side from, say that changed bodies were not checked.

   Never check out, fetch or edit in a clone or in `vendor/`. Unpack other versions into a temporary folder.
3. **Look for behaviour changes:** new or changed conditions and early returns, other return values or exceptions, events that are no longer dispatched or dispatched elsewhere, new private checks called from public methods, `@deprecated` in PHP docblocks and JavaScript, and changed `di.xml` entries for the same class.
4. **Report these findings apart from the check's findings**, marked *behaviour, not in the index*: the core file and line, the extension file and line it affects, what changed, and what to test. A body change is a reason to test, not proof of a break.

A clean check replaces neither this nor running the tests: say so, and say which hot spots you read.

Keep it focused: plugins, preferences and extended classes first, then events, then the rest. When the list is long, ask the user before reading everything.

## Planning an upgrade

1. `compare_releases` with both releases gives the size of the upgrade per module.
2. Run `check_extension` with the same releases as `core_from` and `core_to` for each custom extension and theme.
3. Group the findings by extension, breaking first. Name file, line, the change and the fix.
4. Do the deep dive above for each extension and add its behaviour findings.
5. List what was not covered: skipped packages, unmatched usages, Adobe Commerce modules, hot spots you did not read.
6. After a fix, run the check again and confirm that the finding is gone. A finding on the old API is gone once the code no longer uses it.

## Fixing code for more than one version

When an extension supports several versions, confirm with `get_surface` that the replacement exists in the oldest and the newest supported one. If it does not, ask before raising the minimum version in `composer.json`.
