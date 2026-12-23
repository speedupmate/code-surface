<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\Routes;

use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Extractor\Extractor;
use CodeSurface\Extractor\Support\ItemCollector;
use CodeSurface\Package\PackageTree;
use CodeSurface\Parse\Xml\XmlService;
use CodeSurface\Snapshot\ExtractorRef;
use CodeSurface\Snapshot\Key;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\SourceLocation;

/**
 * `routes`: `etc/<area>/routes.xml` routes, keyed `route:<area>/<frontName>` (the route id when a
 * declaration only adds a module to an existing route). Attributes: router id, route id, and the modules that
 * serve the route, in declaration order with their `before`/`after` placement.
 */
final class RoutesExtractor implements Extractor
{
    public const VERSION = 1;

    public function id(): string
    {
        return 'routes';
    }

    public function kind(): Kind
    {
        return Kind::routes();
    }

    public function version(): int
    {
        return self::VERSION;
    }

    public function dependsOn(): array
    {
        return [];
    }

    public function extract(PackageTree $tree, ExtractionContext $context): iterable
    {
        $xml = $context->service(XmlService::class);
        $items = new ItemCollector(Kind::routes(), new ExtractorRef($this->id(), $this->version()));
        foreach ($xml->moduleFiles('~^etc/[a-z_]+/routes\.xml$~') as $file) {
            $area = $xml->area($file);
            $doc = $xml->load($file);
            if ($area === null || !$doc->ok()) {
                $context->diagnostics->increment($area === null ? 'unknown_area' : 'xml_error');
                continue;
            }
            foreach (XmlService::children($doc->dom->documentElement, 'router') as $router) {
                foreach (XmlService::children($router, 'route') as $route) {
                    $id = $route->getAttribute('id');
                    $front = XmlService::attr($route, 'frontName') ?? $id;
                    if ($front === '') {
                        $context->diagnostics->increment('route_without_name');
                        continue;
                    }
                    $modules = [];
                    foreach (XmlService::children($route, 'module') as $m) {
                        $place = XmlService::attr($m, 'before') !== null ? ' before ' . XmlService::attr($m, 'before') : (XmlService::attr($m, 'after') !== null ? ' after ' . XmlService::attr($m, 'after') : '');
                        $modules[] = $m->getAttribute('name') . $place;
                    }
                    $key = "route:$area/" . Key::segment($front);
                    $loc = new SourceLocation($file, max(1, $route->getLineNo()));
                    if ($items->has($key)) {
                        $context->diagnostics->increment('duplicate_route');
                        $items->addSource($key, $loc);
                        continue;
                    }
                    $items->set($key, ['id' => $id, 'modules' => $modules, 'router' => $router->getAttribute('id')], $loc);
                }
            }
        }
        return $items->items();
    }
}
