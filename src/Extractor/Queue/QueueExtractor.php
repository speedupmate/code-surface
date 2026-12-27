<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\Queue;

use CodeSurface\Extractor\Support\XmlItems;
use CodeSurface\Parse\Xml\XmlService;
use CodeSurface\Snapshot\Key;
use CodeSurface\Snapshot\StringCap;

/**
 * `queue`: message queues. `topic:` with its handlers (communication.xml), `consumer:` (queue_consumer.xml), `publisher:<topic>`
 * (queue_publisher.xml), `binding:<exchange>/<id>` (queue_topology.xml) and `broker:<topic>` (queue.xml, the older form).
 */
final class QueueExtractor extends XmlItems
{
    public const VERSION = 1;

    public function id(): string
    {
        return 'queue';
    }

    public function version(): int
    {
        return self::VERSION;
    }

    protected function files(): array
    {
        return ['~^etc/communication\.xml$~' => 'topics', '~^etc/queue_consumer\.xml$~' => 'consumers', '~^etc/queue_publisher\.xml$~' => 'publishers',
            '~^etc/queue_topology\.xml$~' => 'bindings', '~^etc/queue\.xml$~' => 'brokers'];
    }

    protected function topics(\DOMElement $root, string $file): void
    {
        foreach (XmlService::children($root, 'topic') as $t) {
            if (($name = $this->name($t, 'name')) !== null) {
                $handlers = array_map(static fn (\DOMElement $h): string => StringCap::apply(ltrim(trim($h->getAttribute('type')), '\\') . '::' . $h->getAttribute('method') . (XmlService::bool($h, 'disabled', false) ? ' (disabled)' : '')), XmlService::children($t, 'handler'));
                $this->add('topic:' . Key::name($name), ['handlers' => $handlers, 'request' => self::className($t, 'request'), 'response' => self::className($t, 'response'),
                    'schema' => self::className($t, 'schema'), 'synchronous' => XmlService::bool($t, 'is_synchronous', null)], $file, $t);
            }
        }
    }

    protected function consumers(\DOMElement $root, string $file): void
    {
        foreach (XmlService::children($root, 'consumer') as $c) {
            if (($name = $this->name($c, 'name')) !== null) {
                $this->add('consumer:' . Key::name($name), ['connection' => self::text($c, 'connection'), 'handler' => self::className($c, 'handler'), 'instance' => self::className($c, 'consumerInstance'),
                    'max_messages' => self::text($c, 'maxMessages'), 'only_spawn_when_messages' => XmlService::bool($c, 'onlySpawnWhenMessageAvailable', null), 'queue' => self::text($c, 'queue')], $file, $c);
            }
        }
    }

    protected function publishers(\DOMElement $root, string $file): void
    {
        foreach (XmlService::children($root, 'publisher') as $p) {
            if (($name = $this->name($p, 'topic')) !== null) {
                $connections = array_map(static fn (\DOMElement $c): string => StringCap::apply($c->getAttribute('name') . ' exchange=' . $c->getAttribute('exchange') . (XmlService::bool($c, 'disabled', false) ? ' (disabled)' : '')), XmlService::children($p, 'connection'));
                $this->add('publisher:' . Key::name($name), ['connections' => $connections, 'disabled' => XmlService::bool($p, 'disabled', null), 'queue' => self::text($p, 'queue')], $file, $p);
            }
        }
    }

    protected function bindings(\DOMElement $root, string $file): void
    {
        foreach (XmlService::children($root, 'exchange') as $e) {
            $exchange = $this->name($e, 'name');
            foreach ($exchange === null ? [] : XmlService::children($e, 'binding') as $b) {
                if (($id = $this->name($b, 'id')) !== null) {
                    $this->add('binding:' . Key::segment($exchange) . '/' . Key::segment($id), ['connection' => self::text($e, 'connection'), 'destination' => self::text($b, 'destination'),
                        'disabled' => XmlService::bool($b, 'disabled', null), 'topic' => self::text($b, 'topic')], $file, $b);
                }
            }
        }
    }

    protected function brokers(\DOMElement $root, string $file): void
    {
        foreach (XmlService::children($root, 'broker') as $b) {
            if (($name = $this->name($b, 'topic')) !== null) {
                $queues = array_map(static fn (\DOMElement $q): string => StringCap::apply($q->getAttribute('name') . ' consumer=' . $q->getAttribute('consumer') . ($q->hasAttribute('handler') ? ' handler=' . ltrim($q->getAttribute('handler'), '\\') : '')), XmlService::children($b, 'queue'));
                $this->add('broker:' . Key::name($name), ['exchange' => self::text($b, 'exchange'), 'queues' => $queues, 'type' => self::text($b, 'type')], $file, $b);
            }
        }
    }
}
