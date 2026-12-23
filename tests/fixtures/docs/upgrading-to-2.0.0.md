---
title: test
---
# Upgrading to 2.0.0

Intro paragraph without identifiers.

## Upgrading From Acme 1.x

### Backward Incompatible Changes

- Requires `acme/runtime` `~3.0` and PHP 8.2.
- The **`Acme\Demo\Form`** class is rebuilt. Review `form/view.phtml`.
  The second line of the same bullet mentions `Acme\Demo\Other`.
- Pages need `<update handle="acme_startup"/>`.
- Observers of `acme_<event>` events need a change.
    - Nested bullet with `Form::init(?callable $callback = null)`.

??? info "Methods whose signature changed"
    - `Form::edit($id = null)` and `Helper::run(): static`
    - `WithAttributes` now extends `AbstractModifier`

See [the other page](other.md#somewhere) for details.

### Backward Incompatible Changes

- A plain `wire:model` stays deferred; use `wire:model.live`.
- `Acme.emit()` and `acme:load` and `dev/acme/loader/enable`, version `2.0.1`, type `array`.

```php
// `Ignored\InCode` must not appear
```

## [2.0.0] - 2026-10-27

### Changed

- Hyvä ü heading test is below.

## Hyvä Ünïcode Heading
