<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Support;

use CodeSurface\Snapshot\ExtractorRef;
use CodeSurface\Snapshot\Item;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\KeyGrammar;
use CodeSurface\Snapshot\Obj;
use CodeSurface\Snapshot\SourceLocation;

/**
 * Synthetic items, one per item type. Names are invented (Acme), never vendor code.
 */
final class ContractItems
{
    /** @return list<Item> */
    public static function all(): array
    {
        $l = static fn (string $p, int $line = 1, ?int $end = null): array => [new SourceLocation($p, $line, $end)];
        $doc = ['api' => false, 'deprecated' => null];
        $param = new Obj(['by_ref' => false, 'default' => null, 'name' => 'callback', 'promoted' => null, 'type' => '?callable', 'variadic' => false]);
        $param2 = new Obj(['by_ref' => false, 'default' => "'x'", 'name' => 'alpha', 'promoted' => 'protected', 'type' => 'string', 'variadic' => false]);
        $C = 'Acme\\Demo\\Model\\Thing';
        $spec = [
            ['php-api', "class:$C", ['type' => 'class', 'abstract' => true, 'final' => false, 'readonly' => false, 'extends' => ['Acme\\Demo\\Model\\Base'], 'implements' => ['Acme\\Demo\\Api\\ThingInterface', 'Acme\\Demo\\Api\\AInterface'], 'traits' => [], 'enum_backing' => null, 'php_attributes' => [], ...$doc], $l('src/Model/Thing.php', 9, 40)],
            ['php-api', "method:$C::init", ['visibility' => 'public', 'static' => false, 'final' => false, 'abstract' => false, 'by_ref_return' => false, 'params' => [$param, $param2], 'return_type' => 'self', 'php_attributes' => [], 'magic' => false, 'doc_return_type' => null, 'api' => true, 'deprecated' => 'Use start()'], $l('src/Model/Thing.php', 20, 25)],
            ['php-api', "const:$C::MODE", ['visibility' => 'public', 'final' => false, 'type' => null, 'value' => "'fast'", ...$doc], $l('src/Model/Thing.php', 12)],
            ['php-api', 'case:Acme\\Demo\\Model\\Color::Red', ['value' => "'red'"], $l('src/Model/Color.php', 7)],
            ['php-api', "property:$C::\$name", ['visibility' => 'protected', 'static' => false, 'readonly' => false, 'type' => '?string', 'default' => 'null', 'has_default' => true, 'hooks' => [], ...$doc], $l('src/Model/Thing.php', 14)],
            ['php-api', 'alias:Acme\\Old\\Thing', ['target' => $C], $l('src/aliases.php', 3)],
            ['php-api', 'function:Acme\\Demo\\helper', ['by_ref_return' => false, 'params' => [], 'return_type' => 'void', 'php_attributes' => [], ...$doc], $l('src/functions.php', 5, 8)],
            ['layout', 'handle:frontend/acme_demo_index', ['updates' => ['acme_demo_base'], 'page_layout' => '1column'], $l('src/view/frontend/layout/acme_demo_index.xml')],
            ['layout', 'page-layout:frontend/acme-wide', ['updates' => []], $l('src/view/frontend/page_layout/acme-wide.xml')],
            ['templates', 'template:frontend/Acme_Demo::thing/view.phtml', ['context_variables' => ['block', 'escaper'], 'calls' => ['$block->getThing', '$escaper->escapeHtml'], 'view_models' => [], 'child_html' => ['acme.child'], 'wire' => ['model=thing.name'], 'content_hash' => '0123456789abcdef'], $l('src/view/frontend/templates/thing/view.phtml')],
            ['magewire', 'component:Acme\\Demo\\Magewire\\Form', ['magewire_major' => 3, 'abstract' => false, 'extends' => 'Magewirephp\\Magewire\\Component', 'php_attributes' => [], 'uncallables' => [], 'loader' => [], 'lifecycle_hooks' => ['mount'], 'layout_bindings' => ['frontend/acme_demo_index/acme.form']], $l('src/Magewire/Form.php', 8, 30)],
            ['magewire', 'property:Acme\\Demo\\Magewire\\Form::$value', ['type' => 'string', 'default' => "''", 'php_attributes' => [], 'declared_in' => 'Acme\\Demo\\Magewire\\Form'], $l('src/Magewire/Form.php', 10)],
            ['magewire', 'method:Acme\\Demo\\Magewire\\Form::save', ['params' => [], 'return_type' => 'void', 'php_attributes' => [], 'declared_in' => 'Acme\\Demo\\Magewire\\Form'], $l('src/Magewire/Form.php', 20, 24)],
            ['magewire', 'listener:Acme\\Demo\\Magewire\\Form@thing_saved', ['handler' => 'refresh', 'via' => 'property'], $l('src/Magewire/Form.php', 12)],
            ['magewire', 'out:Acme\\Demo\\Magewire\\Form@emit:thing_saved', [], $l('src/Magewire/Form.php', 22)],
            ['js-events', 'dispatch:acme:thing-saved', ['mechanisms' => ['dispatchEvent'], 'targets' => ['window']], $l('src/view/frontend/templates/thing/view.phtml', 12)],
            ['js-events', 'listen:acme:thing-saved', ['mechanisms' => ['alpine-on'], 'targets' => ['window']], $l('src/view/frontend/templates/thing/view.phtml', 5)],
            ['js-events', 'api:acmeApi.things.save', ['deprecated' => null, 'roles' => ['defined', 'used']], $l('src/view/frontend/templates/thing/view.phtml', 15)],
            ['magento-events', 'dispatch:acme_thing_saved', ['dispatchers' => ["$C::save"]], $l('src/Model/Thing.php', 33)],
            ['magento-events', 'observer:frontend/acme_thing_saved/acme_log', ['instance' => 'Acme\\Demo\\Observer\\Log', 'method' => 'execute', 'disabled' => false, 'shared' => true], $l('src/etc/frontend/events.xml', 4)],
            ['config', 'section:acme', ['tab' => 'acme', 'resource' => 'Acme_Demo::config', 'show_in' => ['default', 'store', 'website']], $l('src/etc/adminhtml/system.xml', 4)],
            ['config', 'group:acme/general', ['show_in' => ['default'], 'frontend_model' => null, 'depends' => new Obj()], $l('src/etc/adminhtml/system.xml', 6)],
            ['config', 'field:acme/general/enabled', ['type' => 'select', 'source_model' => 'Magento\\Config\\Model\\Config\\Source\\Yesno', 'backend_model' => null, 'frontend_model' => null, 'config_path' => null, 'show_in' => ['default', 'website'], 'can_restore' => true, 'depends' => new Obj(['mode' => '1']), 'validate' => null], $l('src/etc/adminhtml/system.xml', 8)],
            ['config', 'default:default/acme/general/enabled', ['value' => '1'], $l('src/etc/config.xml', 5)],
            ['di', 'preference:global/Acme\\Demo\\Api\\ThingInterface', ['type' => $C], $l('src/etc/di.xml', 3)],
            ['di', 'plugin:frontend/Magento\\Checkout\\Model\\Session/acme_session', ['type' => 'Acme\\Demo\\Plugin\\Session', 'sort_order' => 10, 'disabled' => false], $l('src/etc/frontend/di.xml', 4)],
            ['di', 'virtual-type:global/AcmeThingLogger', ['type' => 'Monolog\\Logger', 'shared' => null], $l('src/etc/di.xml', 8)],
            ['di', 'type:global/Acme\\Demo\\Model\\Registry', ['shared' => false], $l('src/etc/di.xml', 12)],
            ['di', 'argument:global/AcmeThingLogger/handlers/system', ['xsi_type' => 'object', 'value' => 'Acme\\Demo\\Logger\\Handler', 'shared' => null], $l('src/etc/di.xml', 10)],
            ['db-schema', 'table:acme_thing', ['comment' => 'Things', 'creates' => true, 'disabled' => null, 'engine' => 'innodb', 'on_create' => null, 'resource' => 'default'], $l('src/etc/db_schema.xml', 4)],
            ['db-schema', 'column:acme_thing/thing_id', ['comment' => null, 'default' => null, 'disabled' => null, 'identity' => true, 'nullable' => false, 'on_create' => null, 'on_update' => null, 'size' => null, 'type' => 'int', 'unsigned' => true], $l('src/etc/db_schema.xml', 5)],
            ['db-schema', 'constraint:acme_thing/PRIMARY', ['columns' => ['thing_id'], 'disabled' => null, 'on_delete' => null, 'references' => null, 'type' => 'primary'], $l('src/etc/db_schema.xml', 6)],
            ['db-schema', 'index:acme_thing/ACME_THING_NAME', ['columns' => ['name'], 'disabled' => null, 'type' => 'btree'], $l('src/etc/db_schema.xml', 9)],
            ['cron', 'job:default/acme_clean', ['config_path' => null, 'instance' => 'Acme\\Demo\\Cron\\Clean', 'method' => 'execute', 'schedule' => '0 3 * * *'], $l('src/etc/crontab.xml', 3)],
            ['cron', 'group:acme', ['settings' => ['use_separate_process=1']], $l('src/etc/cron_groups.xml', 3)],
            ['webapi', 'rest:GET/V1/acme/:id', ['class' => 'Acme\\Demo\\Api\\ThingInterface', 'method' => 'get', 'parameters' => [], 'resources' => ['Acme_Demo::things'], 'secure' => null, 'soap_operation' => null], $l('src/etc/webapi.xml', 3)],
            ['graphql', 'type:AcmeThing', ['deprecated' => null, 'implements' => ['AcmeEntity'], 'members' => [], 'resolver' => null, 'type' => 'type'], $l('src/etc/schema.graphqls', 1)],
            ['graphql', 'field:AcmeThing/name', ['args' => [], 'cache_identity' => null, 'default' => null, 'deprecated' => 'Use title', 'resolver' => null, 'type' => 'String!'], $l('src/etc/schema.graphqls', 2)],
            ['graphql', 'value:AcmeKind/SHORT', ['deprecated' => null], $l('src/etc/schema.graphqls', 5)],
            ['acl', 'resource:Acme_Demo::things', ['disabled' => null, 'parent' => 'Magento_Backend::admin', 'title' => 'Things'], $l('src/etc/acl.xml', 5)],
            ['queue', 'topic:acme.thing', ['handlers' => ['Acme\\Demo\\Model\\Consumer::process'], 'request' => 'string', 'response' => null, 'schema' => null, 'synchronous' => false], $l('src/etc/communication.xml', 3)],
            ['queue', 'consumer:acme.thing', ['connection' => null, 'handler' => 'Acme\\Demo\\Model\\Consumer::process', 'instance' => null, 'max_messages' => null, 'only_spawn_when_messages' => null, 'queue' => 'acme.thing'], $l('src/etc/queue_consumer.xml', 3)],
            ['queue', 'publisher:acme.thing', ['connections' => ['amqp exchange=magento'], 'disabled' => null, 'queue' => null], $l('src/etc/queue_publisher.xml', 3)],
            ['queue', 'binding:magento/acmeThing', ['connection' => null, 'destination' => 'acme.thing', 'disabled' => null, 'topic' => 'acme.thing'], $l('src/etc/queue_topology.xml', 4)],
            ['queue', 'broker:acme.thing', ['exchange' => 'magento', 'queues' => ['acme.thing consumer=acme.thing'], 'type' => 'amqp'], $l('src/etc/queue.xml', 3)],
            ['routes', 'route:frontend/acme', ['router' => 'standard', 'id' => 'acme', 'modules' => ['Acme_Demo', 'Acme_Extra before Acme_Demo']], $l('src/etc/frontend/routes.xml', 4)],
        ];
        foreach (KeyGrammar::LAYOUT_OPS as $op => $attrs) {
            $spec[] = ['layout', "element:frontend/acme_demo_index/$op:acme.$op", array_fill_keys($attrs, null), $l('src/view/frontend/layout/acme_demo_index.xml', 5)];
        }
        $items = [];
        foreach ($spec as [$kind, $key, $attrs, $src]) {
            $items[] = new Item(Kind::from($kind), $key, $attrs, $src, new ExtractorRef($kind, 1));
        }
        return $items;
    }
}
