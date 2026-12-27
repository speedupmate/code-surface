<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Extractor;

use CodeSurface\Check\Checker;
use CodeSurface\Check\ExtensionTree;
use CodeSurface\Check\PhpUsages;
use CodeSurface\Check\RawUsage;
use CodeSurface\Check\XmlUsages;
use CodeSurface\Diff\Differ;
use CodeSurface\Diff\Rules\RuleBook;
use CodeSurface\Extractor\Acl\AclExtractor;
use CodeSurface\Extractor\Cron\CronExtractor;
use CodeSurface\Extractor\GraphQl\GraphQlExtractor;
use CodeSurface\Extractor\Queue\QueueExtractor;
use CodeSurface\Extractor\WebApi\WebApiExtractor;
use CodeSurface\Parse\GraphQl\SchemaError;
use CodeSurface\Parse\GraphQl\SchemaParser;
use CodeSurface\Snapshot\Item;
use CodeSurface\Tests\Support\GoldenTestCase;
use CodeSurface\Tests\Support\SnapshotJson as S;

/** Cron jobs, REST endpoints, GraphQL, permissions and message queues: what a package declares, and what an extension uses of it. */
final class ServicesExtractorTest extends GoldenTestCase
{
    private const PACKAGE = self::FIXTURES . '/services/basic/package';

    /** @return array<string, Item> */
    private function read(\CodeSurface\Extractor\Extractor $e): array
    {
        return self::byKey($this->runOn(self::PACKAGE, [$e], $e->id()), $e->id());
    }

    public function testCron(): void
    {
        $r = $this->runOn(self::PACKAGE, [new CronExtractor()], 'cron');
        $i = self::byKey($r, 'cron');
        self::assertSame(['group:acme', 'job:default/acme_clean', 'job:default/acme_send', 'job:default/core_job'], self::keys($i));
        self::assertSame(['config_path' => null, 'instance' => 'Acme\Demo\Cron\Clean', 'method' => 'execute', 'schedule' => '0 3 * * *'], $i['job:default/acme_clean']->attributes);
        self::assertSame('acme/send/schedule', $i['job:default/acme_send']->attributes['config_path']);
        self::assertSame(['schedule_ahead_for=20', 'use_separate_process=1'], $i['group:acme']->attributes['settings']);
        self::assertStringContainsString('job_without_name', (string) json_encode($r->diagnostics['cron']->toObj()));
    }

    public function testRest(): void
    {
        $i = $this->read(new WebApiExtractor());
        self::assertSame(['rest:GET/V1/acme/:id', 'rest:PUT/V1/acme/mine'], self::keys($i));
        self::assertSame(['Acme_Demo::notes', 'Core_Sales::sales'], $i['rest:GET/V1/acme/:id']->attributes['resources']);
        self::assertSame(['class' => 'Core\Sales\Api\OrderInterface', 'method' => 'save', 'parameters' => ['customerId=%customer_id%'], 'resources' => ['self'], 'secure' => true, 'soap_operation' => 'saveMine'], $i['rest:PUT/V1/acme/mine']->attributes);
    }

    public function testPermissions(): void
    {
        $i = $this->read(new AclExtractor());
        self::assertSame(['resource:Acme_Demo::delete', 'resource:Acme_Demo::notes'], self::keys($i), 'one without title is of another module');
        self::assertSame(['disabled' => null, 'parent' => 'Core_Backend::admin', 'title' => 'Notes'], $i['resource:Acme_Demo::notes']->attributes);
        self::assertSame('Acme_Demo::notes', $i['resource:Acme_Demo::delete']->attributes['parent']);
    }

    public function testQueues(): void
    {
        $i = $this->read(new QueueExtractor());
        self::assertSame(['binding:magento/acmeBinding', 'broker:acme.note', 'consumer:acme.consumer', 'publisher:acme.note', 'topic:acme.note'], self::keys($i));
        self::assertSame(['Acme\Demo\Model\Consumer::process'], $i['topic:acme.note']->attributes['handlers']);
        self::assertSame(['core.topic', 'acme.queue', 'amqp'], [$i['binding:magento/acmeBinding']->attributes['topic'], $i['binding:magento/acmeBinding']->attributes['destination'], $i['binding:magento/acmeBinding']->attributes['connection']]);
        self::assertSame(['Acme\Demo\Model\Consumer::process', '100'], [$i['consumer:acme.consumer']->attributes['handler'], $i['consumer:acme.consumer']->attributes['max_messages']]);
        self::assertSame(['amqp exchange=magento'], $i['publisher:acme.note']->attributes['connections']);
        self::assertSame(['acme.queue consumer=acme.consumer handler=Acme\Demo\Model\Consumer::process'], $i['broker:acme.note']->attributes['queues']);
    }

    public function testGraphQl(): void
    {
        $i = $this->read(new GraphQlExtractor());
        self::assertSame(['field:AcmeInput/sort', 'field:AcmeInput/text', 'field:AcmeNote/text', 'field:AcmeNote/type', 'field:Cart/acme_notes', 'field:Printable/text', 'field:Query/acmeNotes', 'field:Query/oldNotes',
            'type:AcmeAny', 'type:AcmeDate', 'type:AcmeInput', 'type:AcmeKind', 'type:AcmeNote', 'type:Cart', 'type:Printable', 'type:Query', 'value:AcmeKind/LONG', 'value:AcmeKind/SHORT'], self::keys($i));
        self::assertSame(['args' => ['ids: [ID!]!', 'limit: Int = 20'], 'cache_identity' => 'Acme\Demo\Model\Identity', 'default' => null, 'deprecated' => null, 'resolver' => 'Acme\Demo\Model\Resolver\Notes', 'type' => '[AcmeNote!]!'], $i['field:Query/acmeNotes']->attributes);
        self::assertSame('Use `acmeNotes`', $i['field:Query/oldNotes']->attributes['deprecated']);
        self::assertSame(['CoreEntity', 'Printable'], $i['type:AcmeNote']->attributes['implements']);
        self::assertSame(['AcmeNote', 'CoreEntity'], $i['type:AcmeAny']->attributes['members']);
        self::assertSame('Acme\Demo\Model\TypeResolver', $i['type:Printable']->attributes['resolver']);
        self::assertSame(['none', 'no reason given'], [$i['field:AcmeInput/text']->attributes['default'], $i['value:AcmeKind/LONG']->attributes['deprecated']]);
        self::assertSame([6, 12], [$i['field:Query/acmeNotes']->sources[0]->line, $i['field:AcmeNote/text']->sources[0]->line]);
    }

    public function testBrokenSchemaSaysTheLine(): void
    {
        $this->expectException(SchemaError::class);
        $this->expectExceptionMessage('Line 2: : expected, found "}"');
        (new SchemaParser())->parse("type A {\n  x }");
    }

    public function testRulesAndUsages(): void
    {
        $ctx = ExtensionTree::context(self::PACKAGE);
        $raws = [...(new PhpUsages())->extract($ctx), ...(new XmlUsages())->extract($ctx)];
        $job = static fn (string $schedule, string $class): array => ['cron', 'job:default/core_job', ['config_path' => null, 'instance' => $class, 'method' => 'execute', 'schedule' => $schedule]];
        $permission = static fn (string $id): array => ['acl', "resource:Core_$id", ['disabled' => null, 'parent' => null, 'title' => $id]];
        $rest = static fn (string $method): array => ['webapi', 'rest:GET/V1/acme/:id', ['class' => 'Core\Sales\Api\OrderInterface', 'method' => $method, 'parameters' => [], 'resources' => [], 'secure' => null, 'soap_operation' => null]];
        $type = static fn (string $name, array $implements = []): array => ['graphql', "type:$name", ['deprecated' => null, 'implements' => $implements, 'members' => [], 'resolver' => null, 'type' => 'type']];
        $topic = ['queue', 'topic:core.topic', ['handlers' => [], 'request' => 'string', 'response' => null, 'schema' => null, 'synchronous' => null]];
        $from = S::make('1.0.0', [$job('1 * * * *', 'Core\A'), $permission('Sales::sales'), $permission('Sales::menu'), $permission('Sales::ship'), $permission('Sales::cancel'), $permission('Backend::admin'), $rest('get'), $type('CoreEntity'), $type('CoreSort'), $type('Cart'), $topic]);
        $to = S::make('2.0.0', [$job('2 * * * *', 'Core\A'), $permission('Backend::admin'), $rest('load'), $type('Cart', ['CoreEntity'])]);
        $found = [];
        foreach ((new Checker())->check('acme/core', $raws, $from, $to, (new Differ(RuleBook::default()))->diff($from, $to)->encode())['findings'] as $f) {
            $found[] = "{$f->usage->how} {$f->item['key']} {$f->severity()} " . basename($f->usage->file) . ":{$f->usage->line}";
        }
        sort($found);
        self::assertSame([
            'acl-resource resource:Core_Sales::cancel breaking Send.php:8',
            'acl-resource resource:Core_Sales::menu breaking menu.xml:1',
            'acl-resource resource:Core_Sales::sales breaking webapi.xml:4',
            'acl-resource resource:Core_Sales::ship breaking Send.php:5',
            'cron-job job:default/core_job additive crontab.xml:5',
            'graphql-type type:Cart possibly-breaking schema.graphqls:15',
            'graphql-type type:CoreEntity breaking schema.graphqls:18',
            'graphql-type type:CoreEntity breaking schema.graphqls:9',
            'graphql-type type:CoreSort breaking schema.graphqls:16',
            'queue-topic topic:core.topic breaking Send.php:9',
            'queue-topic topic:core.topic breaking queue_topology.xml:1',
            'webapi-route rest:GET/V1/acme/:id possibly-breaking webapi.xml:2',
        ], $found);
        $methods = array_values(array_unique(array_map(static fn (RawUsage $r): string => $r->target, array_filter($raws, static fn (RawUsage $r): bool => $r->how === 'config-method'))));
        self::assertContains('Core\Sales\Cron\Clean::execute', $methods);
        self::assertContains('Core\Sales\Api\OrderInterface::save', $methods);
        self::assertContains('Core\Sales\Model\Resolver\Orders::resolve', $methods);
        self::assertContains('Acme\Demo\Model\Consumer::process', $methods);
    }

    /** @param array<string, Item> $items @return list<string> */
    private static function keys(array $items): array
    {
        $k = array_keys($items);
        sort($k, SORT_STRING);
        return $k;
    }
}
