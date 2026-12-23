# acme/demo 1.0.0 → 2.0.0

| Field | Value |
|---|---|
| From | `1.0.0` sha256 `aaaaaaaaaaaaaaaa` |
| To | `2.0.0` sha256 `bbbbbbbbbbbbbbbb` |
| Generation | b2 |
| Format / differ | 1 / 1 |
| Docs | commit `cccccccccccc`, index 1 |
| Compat layer | magewire-bc `3.7.2`, v1bc `1.0.1` — covered 1, not-covered 1, unknown 1 |
| Items | added 1, changed 1, removed 3 — breaking 4, possibly-breaking 0, additive 1 |

## Package requirements

- `acme/bridge` — → ^1.0 **breaking** (package.require.added)
- `acme/runtime` ^1.0 → ~3.0 **breaking** (package.require.major-changed) — docs: docs/acme/upgrading-to-2.0.0.md#changes:10

## layout

### additive (1)

- `handle:frontend/acme_startup` added — — → src/view/frontend/layout/acme_startup.xml:1 [layout.handle.added]

## magento-events

### breaking (1)

- `dispatch:acme_saved` removed — src/Form.php:30 → — [magento-events.dispatch.removed] — **covered** by v1bc (event-bridge/v1bc)

## magewire

### breaking (1)

- `listener:Acme\Demo\Form@acme_reset` removed — src/Form.php:8 → — [magewire.listener.removed]

## php-api

### breaking (1)

- `method:Acme\Demo\Form::init` changed: params[0] ∅ → {"by_ref":false,"default":"null","name":"callback","promoted":null,"type":"?c… — src/Form.php:10 → src/Form.php:12 [php-api.method.param-added-optional] — **not-covered** (doc-not-covered/docs) — docs: docs/acme/upgrading-to-2.0.0.md#changes:12

## templates

### breaking (1)

- `template:frontend/Acme_Demo::form.phtml` removed — src/view/frontend/templates/form.phtml:1 → — [templates.template.removed] — **unknown** (pattern/magewire-bc)

## Documented only

- docs/acme/compat.md#known-differences line 9 (Compat › Known Differences) — `Acme.emit()` — section: not-covered
- docs/acme/upgrading-to-2.0.0.md#changes line 14 (Upgrading to 2.0.0 › Changes)

## Not scanned on one side

- `js-events api:Acme.emit`
