<?php

declare(strict_types=1);

namespace CodeSurface\Snapshot;

use CodeSurface\Pack\Pack;
use CodeSurface\Pack\Packs;

/**
 * Key grammar and attribute names per item type.
 * This table is the contract: changing it changes the data format.
 */
final class KeyGrammar
{
    public const FQCN = '[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*';
    public const IDENT = '[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*';
    private const AREA = '(?:global|base|frontend|adminhtml|webapi_rest|webapi_soap|graphql|crontab)';
    public const SEG = '[^/\s]+';
    public const TAIL = '\S+';

    public const LAYOUT_OPS = [
        'block' => ['class', 'template', 'parent', 'before', 'after', 'as', 'ifconfig', 'cacheable', 'arguments', 'actions'],
        'container' => ['parent', 'before', 'after', 'as', 'label_present', 'html_tag', 'html_id', 'html_class'],
        'referenceBlock' => ['class', 'template', 'remove', 'display', 'arguments', 'actions'],
        'referenceContainer' => ['remove', 'display', 'html_tag', 'html_class'],
        'move' => ['destination', 'before', 'after', 'as'],
        'remove' => [],
        'uiComponent' => ['component', 'parent'],
    ];

    /** @var array<string, array<string, array{0: string, 1: list<string>}>>|null */
    private static ?array $table = null;

    /** Forgets the table (the packs changed). */
    public static function reset(): void
    {
        self::$table = null;
    }

    /** @return array<string, array<string, array{0: string, 1: list<string>}>> kind => type => [regex, attributes] */
    public static function table(): array
    {
        if (self::$table !== null) {
            return self::$table;
        }
        $F = self::FQCN;
        $I = self::IDENT;
        $A = self::AREA;
        $S = self::SEG;
        $T = self::TAIL;
        $doc = ['api', 'deprecated'];
        $t = [
            'php-api' => [
                'class' => ["class:$F", ['type', 'abstract', 'final', 'readonly', 'extends', 'implements', 'traits', 'enum_backing', 'php_attributes', ...$doc]],
                'method' => ["method:$F::$I", ['visibility', 'static', 'final', 'abstract', 'by_ref_return', 'params', 'return_type', 'php_attributes', 'magic', 'doc_return_type', ...$doc]],
                'const' => ["const:$F::$I", ['visibility', 'final', 'type', 'value', ...$doc]],
                'case' => ["case:$F::$I", ['value']],
                'property' => ["property:$F::\\$$I", ['visibility', 'static', 'readonly', 'type', 'default', 'has_default', 'hooks', ...$doc]],
                'alias' => ["alias:$F", ['target']],
                'function' => ["function:$F", ['by_ref_return', 'params', 'return_type', 'php_attributes', ...$doc]],
            ],
            'layout' => [
                'handle' => ["handle:$A/$S", ['updates', 'page_layout']],
                'page-layout' => ["page-layout:$A/$S", ['updates']],
            ],
            'templates' => [
                'template' => ["template:$A/[A-Za-z0-9]+_[A-Za-z0-9]+::$T", ['context_variables', 'calls', 'view_models', 'child_html', 'wire', 'content_hash']],
            ],
            'js-events' => [
                'dispatch' => ["dispatch:$T", ['mechanisms', 'targets']],
                'listen' => ["listen:$T", ['mechanisms', 'targets']],
                'api' => ['api:[A-Za-z_$][A-Za-z0-9_$]*(?:\.[A-Za-z_$][A-Za-z0-9_$]*)*', ['deprecated', 'roles']],
            ],
            'magento-events' => [
                'dispatch' => ["dispatch:$T", ['dispatchers']],
                'observer' => ["observer:$A/$S/$S", ['instance', 'method', 'disabled', 'shared']],
            ],
            'config' => [
                'section' => ["section:$S", ['tab', 'resource', 'show_in']],
                'group' => ["group:$S(?:/$S)+", ['show_in', 'frontend_model', 'depends']],
                'field' => ["field:$S(?:/$S){2,}", ['type', 'source_model', 'backend_model', 'frontend_model', 'config_path', 'show_in', 'can_restore', 'depends', 'validate']],
                'default' => ["default:(?:default|websites/$S|stores/$S)(?:/$S)+", ['value']],
            ],
            'di' => [
                'preference' => ["preference:$A/$S", ['type']],
                'plugin' => ["plugin:$A/$S/$S", ['type', 'sort_order', 'disabled']],
                'virtual-type' => ["virtual-type:$A/$S", ['type', 'shared']],
                'type' => ["type:$A/$S", ['shared']],
                'argument' => ["argument:$A/$S/$S(?:/$S)*", ['xsi_type', 'value', 'shared']],
            ],
            'db-schema' => [
                'table' => ["table:$S", ['comment', 'creates', 'disabled', 'engine', 'on_create', 'resource']],
                'column' => ["column:$S/$S", ['comment', 'default', 'disabled', 'identity', 'nullable', 'on_create', 'on_update', 'size', 'type', 'unsigned']],
                'constraint' => ["constraint:$S/$S", ['columns', 'disabled', 'on_delete', 'references', 'type']],
                'index' => ["index:$S/$S", ['columns', 'disabled', 'type']],
            ],
            'cron' => [
                'job' => ["job:$S/$S", ['config_path', 'instance', 'method', 'schedule']],
                'group' => ["group:$S", ['settings']],
            ],
            'webapi' => [
                'rest' => ["rest:[A-Z]+/$T", ['class', 'method', 'parameters', 'resources', 'secure', 'soap_operation']],
            ],
            'graphql' => [
                'type' => ["type:$I", ['deprecated', 'implements', 'members', 'resolver', 'type']],
                'field' => ["field:$I/$I", ['args', 'cache_identity', 'default', 'deprecated', 'resolver', 'type']],
                'value' => ["value:$I/$I", ['deprecated']],
            ],
            'acl' => [
                'resource' => ["resource:$S", ['disabled', 'parent', 'title']],
            ],
            'queue' => [
                'topic' => ["topic:$T", ['handlers', 'request', 'response', 'schema', 'synchronous']],
                'consumer' => ["consumer:$T", ['connection', 'handler', 'instance', 'max_messages', 'only_spawn_when_messages', 'queue']],
                'publisher' => ["publisher:$T", ['connections', 'disabled', 'queue']],
                'binding' => ["binding:$S/$S", ['connection', 'destination', 'disabled', 'topic']],
                'broker' => ["broker:$T", ['exchange', 'queues', 'type']],
            ],
            'routes' => [
                'route' => ["route:$A/$S", ['router', 'id', 'modules']],
            ],
        ];
        $t += Packs::merge(static fn (Pack $p): array => $p->keyGrammar());
        foreach (self::LAYOUT_OPS as $op => $attrs) {
            $t['layout']['element:' . $op] = ["element:$A/$S/$op:$T", $attrs];
        }
        foreach ($t as $kind => $types) {
            foreach ($types as $type => [$regex, $attrs]) {
                sort($attrs, SORT_STRING);
                $t[$kind][$type] = ['~^' . $regex . '$~', $attrs];
            }
        }
        return self::$table = $t;
    }

    /** Item type id for a key, or null when no grammar matches. */
    public static function typeOf(Kind $kind, string $key): ?string
    {
        foreach (self::table()[$kind->value] ?? [] as $type => [$regex]) {
            if (preg_match($regex, $key) === 1) {
                return $type;
            }
        }
        return null;
    }

    /** @return list<string> sorted attribute names of an item type */
    public static function attributesOf(Kind $kind, string $type): array
    {
        return self::table()[$kind->value][$type][1];
    }
}
