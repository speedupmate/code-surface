<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Support;

use CodeSurface\Diff\AttributeChange;
use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Coverage;
use CodeSurface\Diff\DiffDocument;
use CodeSurface\Diff\DiffItem;
use CodeSurface\Diff\DocRef;
use CodeSurface\Diff\DocumentedOnly;
use CodeSurface\Diff\Evidence;
use CodeSurface\Diff\PackageRequireChange;
use CodeSurface\Diff\Severity;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\Obj;

/** Synthetic diff covering every change type, usage, verdict and header block (names are invented). */
final class DiffContract
{
    public static function document(): DiffDocument
    {
        $doc = new DiffDocument('acme/demo', 2, 1, ['version' => '1.0.0', 'snapshot_sha256' => str_repeat('a', 64)], ['version' => '2.0.0', 'snapshot_sha256' => str_repeat('b', 64)]);
        $src = static fn (string $p, int $l): array => [new Obj(['line' => $l, 'path' => $p])];
        $p = static fn (string $name, ?string $type, ?string $default): Obj => new Obj(['by_ref' => false, 'default' => $default, 'name' => $name, 'promoted' => null, 'type' => $type, 'variadic' => false]);
        $method = static fn (array $params): array => ['abstract' => false, 'api' => false, 'by_ref_return' => false, 'deprecated' => null, 'final' => false, 'params' => $params, 'doc_return_type' => null, 'magic' => false, 'php_attributes' => [], 'return_type' => 'self', 'static' => false, 'visibility' => 'public'];

        $init = new DiffItem(Kind::phpApi(), 'method:Acme\\Demo\\Form::init', ChangeType::Changed,
            ['attributes' => $method([]), 'source' => $src('src/Form.php', 10), 'inherited_from' => null],
            ['attributes' => $method([$p('callback', '?callable', 'null')]), 'source' => $src('src/Form.php', 12), 'inherited_from' => null],
            [new AttributeChange('params[0]', null, $p('callback', '?callable', 'null'), 'php-api.method.param-added-optional')],
            ['call' => Severity::Additive, 'override' => Severity::Breaking, 'reference' => Severity::Additive],
            [], ['php-api.method.param-added-optional']);
        $init->docs[] = new DocRef('docs/acme/upgrading-to-2.0.0.md', ['Upgrading to 2.0.0', 'Changes'], 'changes', 12, 'Form::init(?callable $callback = null)');
        $init->coverage = new Coverage('not-covered', 'coverage.doc-not-covered', [new Evidence('doc-not-covered', 'docs', 'docs/acme/compat.md#known-differences:8')]);

        $handle = new DiffItem(Kind::layout(), 'handle:frontend/acme_startup', ChangeType::Added, null,
            ['attributes' => ['page_layout' => null, 'updates' => []], 'source' => $src('src/view/frontend/layout/acme_startup.xml', 1), 'inherited_from' => null],
            [], ['reference' => Severity::Additive, 'render' => Severity::Additive], [], ['layout.handle.added']);

        $event = new DiffItem(Kind::magentoEvents(), 'dispatch:acme_saved', ChangeType::Removed,
            ['attributes' => ['dispatchers' => ['Acme\\Demo\\Form::save']], 'source' => $src('src/Form.php', 30), 'inherited_from' => null],
            null, [], ['listen' => Severity::Breaking, 'reference' => Severity::Additive], [], ['magento-events.dispatch.removed']);
        $event->coverage = new Coverage('covered', 'coverage.event-bridge', [new Evidence('event-bridge', 'v1bc', 'magento-events dispatch:acme_saved')], 'v1bc');

        $tpl = new DiffItem(Kind::templates(), 'template:frontend/Acme_Demo::form.phtml', ChangeType::Removed,
            ['attributes' => ['calls' => [], 'child_html' => [], 'content_hash' => '0123456789abcdef', 'context_variables' => ['block'], 'view_models' => [], 'wire' => []], 'source' => $src('src/view/frontend/templates/form.phtml', 1), 'inherited_from' => null],
            null, [], ['reference' => Severity::Breaking, 'render' => Severity::Breaking], ['template:frontend/Acme_Demo::form/v2.phtml'], ['templates.template.removed']);
        $tpl->coverage = new Coverage('unknown', 'coverage.weak-evidence-only', [new Evidence('pattern', 'magewire-bc', 'js-events dispatch:acme:*')]);

        $listener = new DiffItem(Kind::from('magewire'), 'listener:Acme\\Demo\\Form@acme_reset', ChangeType::Removed,
            ['attributes' => ['handler' => 'reset', 'via' => 'property'], 'source' => $src('src/Form.php', 8), 'inherited_from' => null],
            null, [], ['call' => Severity::Additive, 'listen' => Severity::Breaking, 'override' => Severity::PossiblyBreaking, 'render' => Severity::Additive], [], ['magewire.listener.removed']);

        $doc->items = [$tpl, $listener, $handle, $event, $init];
        $req = new PackageRequireChange('acme/runtime', '^1.0', '~3.0', ChangeType::Changed, Severity::Breaking, 'package.require.major-changed');
        $req->docs[] = new DocRef('docs/acme/upgrading-to-2.0.0.md', ['Upgrading to 2.0.0', 'Changes'], 'changes', 10, 'acme/runtime');
        $doc->requires = [$req, new PackageRequireChange('acme/bridge', null, '^1.0', ChangeType::Added, Severity::Breaking, 'package.require.added')];
        $doc->docs = ['commit' => str_repeat('c', 40), 'index_version' => 1, 'diagnostics' => ['entries' => 4, 'linked' => 2]];
        $doc->documentedOnly = [
            new DocumentedOnly('docs/acme/upgrading-to-2.0.0.md', ['Upgrading to 2.0.0', 'Changes'], 'changes', 14, []),
            new DocumentedOnly('docs/acme/compat.md', ['Compat', 'Known Differences'], 'known-differences', 9, ['Acme.emit()'], 'not-covered'),
        ];
        $doc->coverageLayer = ['magewire-bc' => ['snapshot_sha256' => str_repeat('d', 64), 'version' => '3.7.2'], 'v1bc' => ['snapshot_sha256' => str_repeat('e', 64), 'version' => '1.0.1']];
        $doc->unscanned = ['js-events api:Acme.emit'];
        return $doc;
    }
}
