<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\WebApi;

use CodeSurface\Extractor\Support\XmlItems;
use CodeSurface\Parse\Xml\XmlService;
use CodeSurface\Snapshot\Key;
use CodeSurface\Snapshot\StringCap;

/**
 * `webapi`: REST endpoints of `etc/webapi.xml`, keyed `rest:<METHOD>/<url>` (`rest:GET/V1/products/:sku`). The SOAP operation
 * is the class and method that serve the endpoint.
 */
final class WebApiExtractor extends XmlItems
{
    public const VERSION = 1;

    public function id(): string
    {
        return 'webapi';
    }

    public function version(): int
    {
        return self::VERSION;
    }

    protected function files(): array
    {
        return ['~^etc/webapi\.xml$~' => 'routes'];
    }

    public static function key(\DOMElement $route): string
    {
        return strtoupper(trim($route->getAttribute('method'))) . '/' . ltrim(Key::name(trim($route->getAttribute('url'))), '/');
    }

    protected function routes(\DOMElement $root, string $file): void
    {
        foreach (XmlService::children($root, 'route') as $route) {
            if ($this->name($route, 'url') === null || $this->name($route, 'method') === null) {
                continue;
            }
            $service = XmlService::children($route, 'service')[0] ?? null;
            $resources = [];
            foreach (XmlService::children($route, 'resources') as $r) {
                array_push($resources, ...array_map(static fn (\DOMElement $e): string => StringCap::apply(trim($e->getAttribute('ref'))), XmlService::children($r, 'resource')));
            }
            $forced = [];
            foreach (XmlService::children($route, 'data') as $d) {
                foreach (XmlService::children($d, 'parameter') as $p) {
                    $forced[] = StringCap::apply($p->getAttribute('name') . '=' . trim($p->textContent) . (XmlService::bool($p, 'force', false) ? '' : ' (default)'));
                }
            }
            sort($resources, SORT_STRING);
            sort($forced, SORT_STRING);
            $this->add('rest:' . self::key($route), ['class' => $service === null ? null : self::className($service, 'class'), 'method' => $service === null ? null : self::text($service, 'method'),
                'parameters' => $forced, 'resources' => $resources, 'secure' => XmlService::bool($route, 'secure', null), 'soap_operation' => self::text($route, 'soapOperation')], $file, $route);
        }
    }
}
