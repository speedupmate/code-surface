# acme/dummy 1.0.0

| Field | Value |
|---|---|
| Source | git-archive `1.0.0` |
| Commit | `aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa` |
| Tree | `bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb` |
| Format version | 1 |
| Builder version | 1 |
| Extractors | acl 1, config 1, cron 1, db-schema 1, di 1, graphql 1, js-events 1, layout 1, magento-events 1, magewire 1, php-api 1, queue 1, routes 1, templates 1, webapi 1 |
| Modules | `Acme_Dummy` (src) |
| Requires | `acme/base ^1.0`, `php >=8.2` |
| Excludes | `**/node_modules/**`, `**/tailwind/**`, `.github/**`, `.gitlab/**`, `Test/**`, `dev/**`, `src/Test/**`, `tests/**` |
| Files | json 1, php 1, xml 1 |

| Kind | Items | Diagnostics |
|---|---|---|
| acl | 1 |  |
| config | 4 |  |
| cron | 2 |  |
| db-schema | 4 |  |
| di | 5 |  |
| graphql | 3 |  |
| hyva-checkout | 0 |  |
| js-events | 3 |  |
| layout | 9 |  |
| magento-events | 2 |  |
| magewire | 5 |  |
| php-api | 7 | parse_error 1 |
| queue | 5 |  |
| routes | 1 |  |
| templates | 1 |  |
| webapi | 1 |  |

## acl

### resource (1)

- `Acme_Demo::things` parent=Magento_Backend::admin, title=Things — src/etc/acl.xml:5

## config

### default (1)

- `default/acme/general/enabled` value=1 — src/etc/config.xml:5

### field (1)

- `acme/general/enabled` can_restore=true, depends={mode: 1}, show_in=[default, website], source_model=Magento\Config\Model\Config\Source\Yesno, type=select — src/etc/adminhtml/system.xml:8

### group (1)

- `acme/general` show_in=[default] — src/etc/adminhtml/system.xml:6

### section (1)

- `acme` resource=Acme_Demo::config, show_in=[default, store, website], tab=acme — src/etc/adminhtml/system.xml:4

## cron

### group (1)

- `acme` settings=[use_separate_process=1] — src/etc/cron_groups.xml:3

### job (1)

- `default/acme_clean` instance=Acme\Demo\Cron\Clean, method=execute, schedule=0 3 * * * — src/etc/crontab.xml:3

## db-schema

### column (1)

- `acme_thing/thing_id` identity=true, type=int, unsigned=true — src/etc/db_schema.xml:5

### constraint (1)

- `acme_thing/PRIMARY` columns=[thing_id], type=primary — src/etc/db_schema.xml:6

### index (1)

- `acme_thing/ACME_THING_NAME` columns=[name], type=btree — src/etc/db_schema.xml:9

### table (1)

- `acme_thing` comment=Things, creates=true, engine=innodb, resource=default — src/etc/db_schema.xml:4

## di

### argument (1)

- `global/AcmeThingLogger/handlers/system` value=Acme\Demo\Logger\Handler, xsi_type=object — src/etc/di.xml:10

### plugin (1)

- `frontend/Magento\Checkout\Model\Session/acme_session` sort_order=10, type=Acme\Demo\Plugin\Session — src/etc/frontend/di.xml:4

### preference (1)

- `global/Acme\Demo\Api\ThingInterface` type=Acme\Demo\Model\Thing — src/etc/di.xml:3

### type (1)

- `global/Acme\Demo\Model\Registry` — src/etc/di.xml:12

### virtual-type (1)

- `global/AcmeThingLogger` type=Monolog\Logger — src/etc/di.xml:8

## graphql

### field (1)

- `AcmeThing/name` deprecated=Use title, type=String! — src/etc/schema.graphqls:2

### type (1)

- `AcmeThing` implements=[AcmeEntity], type=type — src/etc/schema.graphqls:1

### value (1)

- `AcmeKind/SHORT` — src/etc/schema.graphqls:5

## js-events

### api (1)

- `acmeApi.things.save` roles=[defined, used] — src/view/frontend/templates/thing/view.phtml:15

### dispatch (1)

- `acme:thing-saved` mechanisms=[dispatchEvent], targets=[window] — src/view/frontend/templates/thing/view.phtml:12

### listen (1)

- `acme:thing-saved` mechanisms=[alpine-on], targets=[window] — src/view/frontend/templates/thing/view.phtml:5

## layout

### element:block (1)

- `frontend/acme_demo_index/block:acme.block` — src/view/frontend/layout/acme_demo_index.xml:5

### element:container (1)

- `frontend/acme_demo_index/container:acme.container` — src/view/frontend/layout/acme_demo_index.xml:5

### element:move (1)

- `frontend/acme_demo_index/move:acme.move` — src/view/frontend/layout/acme_demo_index.xml:5

### element:referenceBlock (1)

- `frontend/acme_demo_index/referenceBlock:acme.referenceBlock` — src/view/frontend/layout/acme_demo_index.xml:5

### element:referenceContainer (1)

- `frontend/acme_demo_index/referenceContainer:acme.referenceContainer` — src/view/frontend/layout/acme_demo_index.xml:5

### element:remove (1)

- `frontend/acme_demo_index/remove:acme.remove` — src/view/frontend/layout/acme_demo_index.xml:5

### element:uiComponent (1)

- `frontend/acme_demo_index/uiComponent:acme.uiComponent` — src/view/frontend/layout/acme_demo_index.xml:5

### handle (1)

- `frontend/acme_demo_index` page_layout=1column, updates=[acme_demo_base] — src/view/frontend/layout/acme_demo_index.xml:1

### page-layout (1)

- `frontend/acme-wide` — src/view/frontend/page_layout/acme-wide.xml:1

## magento-events

### dispatch (1)

- `acme_thing_saved` dispatchers=[Acme\Demo\Model\Thing::save] — src/Model/Thing.php:33

### observer (1)

- `frontend/acme_thing_saved/acme_log` instance=Acme\Demo\Observer\Log, method=execute, shared=true — src/etc/frontend/events.xml:4

## magewire

### component (1)

- `Acme\Demo\Magewire\Form` extends=Magewirephp\Magewire\Component, layout_bindings=[frontend/acme_demo_index/acme.form], lifecycle_hooks=[mount], magewire_major=3 — src/Magewire/Form.php:8

### listener (1)

- `Acme\Demo\Magewire\Form@thing_saved` handler=refresh, via=property — src/Magewire/Form.php:12

### method (1)

- `Acme\Demo\Magewire\Form::save` `save(): void` declared_in=Acme\Demo\Magewire\Form — src/Magewire/Form.php:20

### out (1)

- `Acme\Demo\Magewire\Form@emit:thing_saved` — src/Magewire/Form.php:22

### property (1)

- `Acme\Demo\Magewire\Form::$value` declared_in=Acme\Demo\Magewire\Form, default='', type=string — src/Magewire/Form.php:10

## php-api

### alias (1)

- `Acme\Old\Thing` target=Acme\Demo\Model\Thing — src/aliases.php:3

### case (1)

- `Acme\Demo\Model\Color::Red` value='red' — src/Model/Color.php:7

### class (1)

- `Acme\Demo\Model\Thing` abstract=true, extends=[Acme\Demo\Model\Base], implements=[Acme\Demo\Api\AInterface, Acme\Demo\Api\ThingInterface], type=class — src/Model/Thing.php:9

### const (1)

- `Acme\Demo\Model\Thing::MODE` value='fast', visibility=public — src/Model/Thing.php:12

### function (1)

- `Acme\Demo\helper` `Acme\Demo\helper(): void` — src/functions.php:5

### method (1)

- `Acme\Demo\Model\Thing::init` `public init(?callable $callback, protected string $alpha = 'x'): self` deprecated=Use start(), api=true — src/Model/Thing.php:20

### property (1)

- `Acme\Demo\Model\Thing::$name` default=null, has_default=true, type=?string, visibility=protected — src/Model/Thing.php:14

## queue

### binding (1)

- `magento/acmeThing` destination=acme.thing, topic=acme.thing — src/etc/queue_topology.xml:4

### broker (1)

- `acme.thing` exchange=magento, queues=[acme.thing consumer=acme.thing], type=amqp — src/etc/queue.xml:3

### consumer (1)

- `acme.thing` handler=Acme\Demo\Model\Consumer::process, queue=acme.thing — src/etc/queue_consumer.xml:3

### publisher (1)

- `acme.thing` connections=[amqp exchange=magento] — src/etc/queue_publisher.xml:3

### topic (1)

- `acme.thing` handlers=[Acme\Demo\Model\Consumer::process], request=string — src/etc/communication.xml:3

## routes

### route (1)

- `frontend/acme` id=acme, modules=[Acme_Demo, Acme_Extra before Acme_Demo], router=standard — src/etc/frontend/routes.xml:4

## templates

### template (1)

- `frontend/Acme_Demo::thing/view.phtml` calls=[$block->getThing, $escaper->escapeHtml], child_html=[acme.child], content_hash=0123456789abcdef, context_variables=[block, escaper], wire=[model=thing.name] — src/view/frontend/templates/thing/view.phtml:1

## webapi

### rest (1)

- `GET/V1/acme/:id` class=Acme\Demo\Api\ThingInterface, method=get, resources=[Acme_Demo::things] — src/etc/webapi.xml:3
