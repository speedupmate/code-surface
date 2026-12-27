# Differ and Severity Rules

## Intent

Compare two snapshots of one package and generation, and classify every change with an explicit, named rule. Severity must be explainable: every `changes` entry carries the rule id, and the item severity is the maximum over its impacts.

## Matching

1. Load both `surface.json` files; refuse when `package.name` or `builder_version` differ.
2. Index items by (`kind`, `key`). Keys only in `from` → `removed`; only in `to` → `added`; in both with different canonical `attributes` → `changed`. Source locations never make a change.
3. **Inherited-member fallback** (`php-api` `method:`, `property:`, `const:`; `magewire` members already repeat inherited ones): when `Class::member` is missing on one side but the class exists on that side, walk that side's `class:` items (`extends`, then `traits`) inside the snapshot; if an ancestor declares the member, compare with that declaration, set `inherited_from`, and classify as `changed` (or drop the item when the attributes are equal: moving a method into a parent is not a change for callers; the rule `php-api.member.moved-to-ancestor` is recorded as `additive` with impacts `call: additive`, `override: possibly-breaking`).
4. `related`: for removed and added items, keys on the other side with the same short name.
5. Package block from the two headers' `package.requires`.
6. Sort, validate, encode.

## Attribute Deltas

Compared per attribute after canonical normalisation:

- Scalars: `before` → `after`.
- Sets (sorted lists): added and removed members.
- Ordered `params`: aligned by position; a parameter is "renamed" when type, default and position are equal and only `name` differs; "added"/"removed" at the end; anything else is "changed" at that position with the sub-attributes that differ.
- Objects (`arguments`, `depends`): per key, recursively.

## Severity Rules

Each rule has an id `<kind>.<item type>.<what>`, impacts per usage, and the item severity is the max over the impacts of all its rules. Additions of new items are `additive` for every usage unless a row says otherwise. A rule table in code mirrors these tables exactly and is the only source of truth at runtime; a unit test checks every id below exists in code and vice versa.

### `php-api`

| Rule id | When | call | override | reference |
|---|---|---|---|---|
| `php-api.class.removed` | class-like removed (no alias on the same side) | breaking | breaking | breaking |
| `php-api.class.type-changed` | `type` changed (class ↔ interface/trait/enum) | breaking | breaking | breaking |
| `php-api.class.became-abstract` / `became-final` / `became-readonly` | flag false → true | breaking (abstract: instantiation) / additive / additive | breaking | additive |
| `php-api.class.parent-changed` | `extends` changed | possibly-breaking | breaking | additive |
| `php-api.class.interface-removed` | member removed from `implements` / interface `extends` | breaking (type checks) | possibly-breaking | additive |
| `php-api.class.interface-added` | member added to `implements` | additive | possibly-breaking | additive |
| `php-api.class.traits-changed` | `traits` changed | possibly-breaking | possibly-breaking | additive |
| `php-api.class.attributes-changed` | `php_attributes` changed | possibly-breaking | possibly-breaking | additive |
| `php-api.class.deprecated` | `deprecated` null → set | possibly-breaking | possibly-breaking | possibly-breaking |
| `php-api.class.api-changed` | `api` flag changed | additive | additive | additive |
| `php-api.interface.method-added` | method added to an interface | additive | breaking | additive |
| `php-api.method.abstract-added` | abstract method added to a class | additive | breaking | additive |
| `php-api.method.removed` | method removed (after inherited fallback) | breaking | breaking | breaking |
| `php-api.method.magic-removed` | docblock `@method` removed (magic member: `__call` or a convention may still answer it; differ 2, 2026-12-20) | possibly-breaking | possibly-breaking | possibly-breaking |
| `php-api.method.magic-changed` | docblock `@method` changed on both sides (documentation, no declared signature; differ 3) | possibly-breaking | possibly-breaking | additive |
| `php-api.method.constructor-compatible` | constructor: parameter added last with a default or variadic, default added, or `promoted` changed (PHP does not compare constructors with the parent's; not for abstract and interface constructors; differ 3) | additive | additive | additive |
| `php-api.method.visibility-narrowed` | public → protected | breaking | possibly-breaking | breaking |
| `php-api.method.visibility-widened` | protected → public | additive | breaking (override must widen too) | additive |
| `php-api.method.static-changed` | `static` toggled | breaking | breaking | breaking |
| `php-api.method.became-final` / `became-abstract` | flag false → true | additive / breaking | breaking | additive |
| `php-api.method.return-type-changed` | `return_type` changed | possibly-breaking | breaking | additive |
| `php-api.method.param-added-required` | parameter added without default | breaking | breaking | additive |
| `php-api.method.param-added-optional` | parameter added with default or variadic | additive | breaking | additive |
| `php-api.method.param-removed` | parameter removed | breaking | breaking | additive |
| `php-api.method.param-renamed` | only `name` differs at a position | possibly-breaking (named arguments) | additive | additive |
| `php-api.method.param-type-changed` | `type` differs | breaking | breaking | additive |
| `php-api.method.param-default-changed` | `default` differs (both set) | possibly-breaking | possibly-breaking | additive |
| `php-api.method.param-default-removed` | default set → none | breaking | breaking | additive |
| `php-api.method.param-byref-or-variadic-changed` | `by_ref` or `variadic` toggled | breaking | breaking | additive |
| `php-api.method.param-promotion-changed` | `promoted` changed | possibly-breaking | breaking | additive |
| `php-api.method.attributes-changed` | `php_attributes` changed | possibly-breaking | possibly-breaking | additive |
| `php-api.method.deprecated` | deprecated null → set | possibly-breaking | possibly-breaking | additive |
| `php-api.member.moved-to-ancestor` | member now inherited, attributes equal | additive | possibly-breaking | additive |
| `php-api.const.removed` / `value-changed` / `visibility-narrowed` / `type-changed` / `became-final` | as named | breaking / possibly-breaking / breaking / possibly-breaking / additive | breaking / possibly-breaking / possibly-breaking / breaking / breaking | additive |
| `php-api.case.removed` / `value-changed` | as named | breaking / breaking | breaking / breaking | breaking / breaking |
| `php-api.property.removed` / `type-changed` / `visibility-narrowed` / `became-readonly` / `static-changed` | as named | breaking | breaking | additive |
| `php-api.property.default-changed` / `hooks-changed` | as named | possibly-breaking | possibly-breaking | additive |
| `php-api.alias.removed` / `target-changed` | as named | breaking / possibly-breaking | breaking / possibly-breaking | breaking / possibly-breaking |
| `php-api.function.*` | functions use the `php-api.method.*` ids, usages `call` only | | | |
| `php-api.class.added` / `method.added` / `const.added` / `case.added` / `property.added` / `alias.added` | item added | additive | additive | additive |
| `php-api.class.replaced-by-alias` | class removed but `alias:<same FQCN>` exists in `to` | additive | possibly-breaking | additive |
| `php-api.class.enum-backing-changed` | `enum_backing` changed | breaking | breaking | breaking |
| `php-api.class.flag-relaxed` / `method.flag-relaxed` / `const.flag-relaxed` / `property.flag-relaxed` | a flag true → false, or visibility widened (const, property) | additive | additive | additive |
| `php-api.method.param-default-added` | a parameter gained a default (overrides must keep it optional) | additive | breaking | additive |
| `php-api.member.doc-changed` | `api` changed, or `deprecated` removed or reworded, on a member | additive | additive | additive |

### `layout`

| Rule id | When | reference | render |
|---|---|---|---|
| `layout.handle.added` | handle or page layout added | additive | additive |
| `layout.handle.removed` | handle or page layout removed | breaking | breaking |
| `layout.handle.updates-changed` / `page-layout-changed` | as named | possibly-breaking | possibly-breaking |
| `layout.element.added` | element added | additive | additive |
| `layout.element.removed` | block/container/referenceBlock/… removed from the handle | breaking | breaking |
| `layout.element.class-changed` | `class` (or uiComponent `component`) changed | breaking | breaking |
| `layout.element.template-changed` | `template` changed | possibly-breaking | breaking (template overrides stop applying) |
| `layout.element.parent-changed` | `parent` changed | possibly-breaking | possibly-breaking |
| `layout.element.order-changed` | `before`, `after`, `as`, `destination` changed | possibly-breaking | possibly-breaking |
| `layout.element.arguments-changed` | an argument added, removed or changed (path in `changes`) | possibly-breaking | possibly-breaking |
| `layout.element.arguments-component-changed` | the `magewire` or view-model argument changed | breaking | possibly-breaking |
| `layout.element.flags-changed` | `remove`, `display`, `ifconfig`, `cacheable` changed | possibly-breaking | possibly-breaking |
| `layout.element.actions-changed` | `actions` changed | possibly-breaking | possibly-breaking |
| `layout.element.label-changed` | `label_present` changed | additive | additive |
| `layout.element.html-changed` | `html_tag`, `html_id`, `html_class` changed | additive | possibly-breaking |

### `templates`

| Rule id | When | reference | render |
|---|---|---|---|
| `templates.template.added` | template added | additive | additive |
| `templates.template.removed` | template removed | breaking | breaking |
| `templates.template.content-changed` | `content_hash` changed (PHP comments and whitespace do not count) | additive | possibly-breaking (overrides need review) |
| `templates.template.context-added` | `context_variables`, `view_models` or `calls` gained members (a custom block or view model must provide them) | additive | possibly-breaking |
| `templates.template.context-removed` | those lost members | additive | additive |
| `templates.template.children-added` / `children-removed` | `child_html` gained / lost names | additive / possibly-breaking | additive / breaking |
| `templates.template.wire-added` / `wire-removed` | `wire` gained / lost directives | additive / additive | additive / breaking |

### `magewire`

| Rule id | When | call | override | listen | render |
|---|---|---|---|---|---|
| `magewire.component.added` / `property.added` / `method.added` / `listener.added` / `out.added` | as named | additive | additive | additive | additive |
| `magewire.component.removed` | component removed | breaking | breaking | breaking | breaking |
| `magewire.component.major-changed` | `magewire_major` changed | breaking | breaking | breaking | breaking |
| `magewire.component.bc-opt-out` | `php_attributes` gained `HandleBackwardsCompatibility(enabled: false)` | breaking | breaking | possibly-breaking | breaking |
| `magewire.component.attributes-changed` | other `php_attributes` change | possibly-breaking | possibly-breaking | additive | possibly-breaking |
| `magewire.component.uncallables-added` / `uncallables-removed` | `uncallables` gained / lost members | breaking / additive | additive | additive | breaking / additive |
| `magewire.component.loader-changed` / `hooks-changed` / `parent-changed` | `loader`, `lifecycle_hooks`, `extends`/`abstract` changed | possibly-breaking | possibly-breaking | additive | possibly-breaking |
| `magewire.component.binding-removed` / `binding-added` | a `layout_bindings` member removed / added | breaking / additive | additive | additive | breaking / additive |
| `magewire.property.removed` / `type-changed` | as named | breaking | breaking | additive | breaking |
| `magewire.property.locked` | `php_attributes` gained `Locked` | additive | additive | additive | breaking |
| `magewire.property.default-changed` / `changed` | `default` / other attributes (`declared_in`, `php_attributes`) changed | possibly-breaking | possibly-breaking | additive | possibly-breaking |
| `magewire.method.removed` / `params-changed` | as named | breaking | breaking | additive | breaking |
| `magewire.method.changed` | `return_type`, `php_attributes`, `declared_in` changed | possibly-breaking | possibly-breaking | additive | possibly-breaking |
| `magewire.listener.removed` | listener removed | additive | possibly-breaking | breaking | additive |
| `magewire.listener.handler-changed` | `handler` or `via` changed | additive | breaking | additive | additive |
| `magewire.out.removed` | outgoing event removed | additive | additive | breaking | additive |

### `js-events`

| Rule id | When | call | listen | render |
|---|---|---|---|---|
| `js-events.dispatch.added` / `listen.added` / `api.added` | as named | additive | additive | additive |
| `js-events.dispatch.removed` | event no longer dispatched | additive | breaking | additive |
| `js-events.dispatch.targets-removed` / `targets-added` | a target removed / only added | additive | breaking / additive | additive |
| `js-events.listen.removed` | event no longer listened to (extensions dispatching it lose effect) | possibly-breaking | additive | additive |
| `js-events.listen.targets-changed` | listener targets changed | possibly-breaking | additive | additive |
| `js-events.event.mechanisms-changed` | mechanisms differ | additive | additive | additive |
| `js-events.api.removed` | path with role `defined` removed, or `defined` dropped from `roles` | breaking | additive | breaking |
| `js-events.api.defined-added` | `defined` added to `roles` | additive | additive | additive |
| `js-events.api.used-only-changed` | only `used` role changes, or a used-only path removed | additive | additive | additive |
| `js-events.api.deprecated` | `deprecated` null → set, from a `@deprecated` comment directly above the member or on its line | possibly-breaking | additive | possibly-breaking |
| `js-events.api.doc-changed` | `deprecated` removed or reworded | additive | additive | additive |
| `js-events.api.root-unscanned` | key missing on one side whose root was not scanned there: the header diagnostic `js-events.api_root_unscanned:<root>`, or configured API bundles that define no path under the root (readable bundles); not an item, listed under `unscanned` | n/a | n/a | n/a |

### `magento-events`

| Rule id | When | listen | reference |
|---|---|---|---|
| `magento-events.dispatch.added` / `observer.added` | as named | additive | additive |
| `magento-events.dispatch.removed` | event no longer dispatched | breaking | additive |
| `magento-events.dispatch.dispatchers-changed` | `dispatchers` added or removed (fires in new or fewer places) | possibly-breaking | additive |
| `magento-events.observer.removed` | observer removed (disabling it by name no longer applies; behaviour gone) | additive | breaking |
| `magento-events.observer.changed` | `instance`, `method`, `disabled`, `shared` changed | additive | possibly-breaking |

### `config`

| Rule id | When | call | reference |
|---|---|---|---|
| `config.node.added` / `default.added` | section, group, field or default added | additive | additive |
| `config.node.removed` | section, group or field removed | breaking | breaking |
| `config.field.path-changed` | `config_path` changed | breaking | breaking |
| `config.field.model-changed` | `type`, `source_model`, `backend_model`, `frontend_model` changed | possibly-breaking | possibly-breaking |
| `config.node.scope-narrowed` / `scope-widened` | `show_in` lost / gained a scope | possibly-breaking / additive | possibly-breaking / additive |
| `config.node.depends-changed` | `depends` changed | additive | possibly-breaking |
| `config.node.validate-changed` / `restore-changed` | `validate` / `can_restore` changed | additive | additive |
| `config.node.tab-or-resource-changed` | section `tab` or `resource` changed | additive | possibly-breaking |
| `config.default.removed` / `value-changed` | as named | possibly-breaking | possibly-breaking |

### `di`

| Rule id | When | override | reference |
|---|---|---|---|
| `di.preference.added` / `virtual-type.added` / `type.added` / `argument.added` | as named | additive | additive |
| `di.preference.removed` / `virtual-type.removed` | as named | breaking | breaking |
| `di.preference.type-changed` / `virtual-type.type-changed` | as named | possibly-breaking | possibly-breaking |
| `di.plugin.added` / `removed` / `type-changed` / `disabled-changed` / `order-changed` | plugin changes (behaviour) | additive | possibly-breaking |
| `di.type.shared-changed` | `shared` of a type or virtual type changed, or a shared declaration removed | possibly-breaking | possibly-breaking |
| `di.argument.removed` / `changed` | argument or array item removed, or its value, `xsi_type` or `shared` changed | possibly-breaking | possibly-breaking |

### Kinds of rule packs

A kind that a separate rule pack adds has its rules in that pack.

### `routes`

Added in generation b7. A `reference` is a URL to the route (`setPath('checkout/onepage/success')`); an `override` is an extension adding its module to the route in its own `routes.xml`.

| Rule id | When | reference | override |
|---|---|---|---|
| `routes.route.added` | as named | additive | additive |
| `routes.route.removed` | as named | breaking | breaking |
| `routes.route.id-changed` | the route id behind a frontName changed | possibly-breaking | breaking |
| `routes.route.router-changed` | the router (`standard`, `admin`) changed | possibly-breaking | possibly-breaking |
| `routes.route.modules-changed` | the modules serving the route or their order changed | additive | possibly-breaking |

### `db-schema`

Added in generation b13. A `reference` is a table a class names (`getTable('quote')`) or a foreign key of the extension; an `override` is an extension that adds its own part to the table in its `db_schema.xml`.

| Rule id | When | override | reference |
|---|---|---|---|
| `db-schema.table.added` / `column.added` / `index.added` | as named | additive | additive |
| `db-schema.table.removed` / `column.removed` | the package no longer declares it | breaking | breaking |
| `db-schema.table.changed` / `column.changed` / `constraint.changed` | an attribute changed: type, size, nullable, default, columns | possibly-breaking | possibly-breaking |
| `db-schema.constraint.added` | a new key or foreign key can refuse rows | possibly-breaking | possibly-breaking |
| `db-schema.constraint.removed` / `index.removed` | as named | possibly-breaking | additive |
| `db-schema.index.changed` | as named | additive | additive |
| `db-schema.comment-changed` | the comment of any of them | additive | additive |

### `cron`

Added in generation b14, like the four kinds below. An `override` is an extension that declares a job or group of the package again in its own `crontab.xml` or `cron_groups.xml`.

| Rule id | When | override | reference |
|---|---|---|---|
| `cron.job.added` / `group.added` | as named | additive | additive |
| `cron.job.removed` / `group.removed` | as named | possibly-breaking | possibly-breaking |
| `cron.job.changed` | another class or method runs | possibly-breaking | possibly-breaking |
| `cron.job.schedule-changed` | the schedule or the setting it is read from | additive | additive |
| `cron.group.changed` | a setting of the group | additive | additive |

### `webapi`

REST endpoints of `webapi.xml`. An `override` is an extension that declares the same method and URL. Requests in templates and JavaScript are not found, so read removed endpoints in the comparison itself.

| Rule id | When | override | reference |
|---|---|---|---|
| `webapi.rest.added` | as named | additive | additive |
| `webapi.rest.removed` | as named | breaking | breaking |
| `webapi.rest.service-changed` | another class or method serves it | possibly-breaking | possibly-breaking |
| `webapi.rest.resources-changed` | another permission is needed | possibly-breaking | possibly-breaking |
| `webapi.rest.changed` | forced parameters, `secure`, SOAP operation | possibly-breaking | possibly-breaking |

### `graphql`

`schema.graphqls`. A `reference` is a type an extension's schema uses; an `override` is an extension that adds to a type or declares a field again.

| Rule id | When | override | reference |
|---|---|---|---|
| `graphql.type.added` / `field.added` / `value.added` | as named | additive | additive |
| `graphql.type.removed` / `field.removed` / `value.removed` | as named | breaking | breaking |
| `graphql.type.changed` / `field.changed` | type, arguments, default, interfaces, members | possibly-breaking | possibly-breaking |
| `graphql.type.resolver-changed` / `field.resolver-changed` | another class resolves it | possibly-breaking | additive |
| `graphql.type.deprecated-changed` / `field.deprecated-changed` / `value.deprecated-changed` | as named | additive | additive |

### `acl`

Permissions of `acl.xml`. A `reference` is a permission an extension asks for (`ADMIN_RESOURCE`, `isAllowed()`, `webapi.xml`, menu, settings, layout, UI components) or puts its own under.

| Rule id | When | override | reference |
|---|---|---|---|
| `acl.resource.added` | as named | additive | additive |
| `acl.resource.removed` | as named | breaking | breaking |
| `acl.resource.changed` | another parent, or disabled | possibly-breaking | possibly-breaking |
| `acl.resource.title-changed` | as named | additive | additive |

### `queue`

Message queues. A `reference` is a topic an extension publishes to or binds; an `override` is an entry of the package it declares again.

| Rule id | When | override | reference |
|---|---|---|---|
| `queue.topic.added` / `consumer.added` / `publisher.added` / `binding.added` / `broker.added` | as named | additive | additive |
| `queue.topic.removed` / `consumer.removed` / `publisher.removed` / `binding.removed` / `broker.removed` | as named | breaking | breaking |
| `queue.topic.changed` / `consumer.changed` / `publisher.changed` / `binding.changed` / `broker.changed` | any attribute | possibly-breaking | possibly-breaking |

### Package block

| Rule id | When | Severity |
|---|---|---|
| `package.require.added` / `removed` | requirement added or removed | breaking for `php`, `magewirephp/*`, `hyva-themes/*`, `magento/*`; possibly-breaking otherwise |
| `package.require.major-changed` | lowest allowed major changed (via `composer/semver`) | breaking |
| `package.require.changed` | other constraint change | possibly-breaking |

## Test Plan

1. Unit tests per rule id with minimal synthetic before/after items (one test class per kind).
2. Inherited fallback: synthetic snapshots where a constructor moves from parent to child, and a method moves to a parent unchanged.
3. Parameter alignment: rename, append optional, append required, change type, remove.
4. Rule table consistency test (spec ids ↔ code ids).

## Acceptance Criteria

- Every rule id in this file exists in code with the impacts listed, and nothing else.
- Gate item 1 rows 1.1–1.16 classify as stated, with these rule ids recorded.
