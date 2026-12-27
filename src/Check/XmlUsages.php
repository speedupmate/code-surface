<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Diff\Usage as U;
use CodeSurface\Extractor\Acl\AclExtractor;
use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Extractor\GraphQl\GraphQlExtractor;
use CodeSurface\Extractor\WebApi\WebApiExtractor;
use CodeSurface\Parse\GraphQl\SchemaError;
use CodeSurface\Parse\GraphQl\SchemaParser;
use CodeSurface\Parse\Php\ClassIndex;
use CodeSurface\Parse\Xml\XmlService;
use CodeSurface\Snapshot\Key;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;

/**
 * Raw XML usages of an extension: di.xml, events.xml, layout, system.xml, cron, REST and GraphQL, permissions, queues, and the files of the rule packs.
 */
final class XmlUsages
{
    /** Whether an after plugin returns what it was given, unchanged. */
    private static function returnsResult(ClassMethod $m): bool
    {
        $result = $m->params[1]->var ?? null;
        if (!str_starts_with($m->name->toLowerString(), 'after') || !$result instanceof Expr\Variable || !is_string($result->name)) {
            return false;
        }
        $is = static fn (?Node $n): bool => $n instanceof Expr\Variable && $n->name === $result->name;
        $finder = new NodeFinder();
        $returns = $finder->findInstanceOf($m->stmts ?? [], Return_::class);
        return $returns !== [] && array_filter($returns, static fn (Return_ $r): bool => !$is($r->expr)) === []
            && $finder->findFirst($m->stmts ?? [], static fn (Node $n): bool => $n instanceof Expr\Assign && $is($n->var)) === null;
    }

    private const XSI = 'http://www.w3.org/2001/XMLSchema-instance';

    /** @return list<RawUsage> */
    public function extract(ExtractionContext $ctx): array
    {
        $xml = $ctx->service(XmlService::class);
        $index = $ctx->service(ClassIndex::class);
        $components = \CodeSurface\Pack\Packs::merge(static fn (\CodeSurface\Pack\Pack $p): array => $p->componentArguments());
        $out = [];
        $u = static function (string $how, string $target, U $usage, string $file, \DOMNode $n, array $extra = []) use (&$out): void {
            $out[] = new RawUsage($how, ltrim(trim($target), '\\'), $usage, $file, max(1, $n->getLineNo()), $extra);
        };
        foreach ($xml->moduleFiles('~^etc/(?:[a-z_]+/)?di\.xml$~') as $file) {
            $doc = $xml->load($file);
            $area = $xml->area($file) ?? 'global';
            if (!$doc->ok()) {
                continue;
            }
            foreach (XmlService::children($doc->dom->documentElement) as $el) {
                if ($el->localName === 'preference') {
                    $u('preference', $el->getAttribute('for'), U::Override, $file, $el);
                    if (trim($el->getAttribute('type')) !== '') {
                        $u('di-object', $el->getAttribute('type'), U::Reference, $file, $el, ['area' => $area]);
                    }
                } elseif ($el->localName === 'virtualType') {
                    $u('virtual-type', $el->getAttribute('type'), U::Reference, $file, $el, ['area' => $area, 'name' => ltrim(trim($el->getAttribute('name')), '\\')]);
                    self::objects($el, static fn (string $t, \DOMElement $n) => $u('di-object', $t, U::Reference, $file, $n, ['area' => $area]));
                } elseif ($el->localName === 'type') {
                    $type = ltrim($el->getAttribute('name'), '\\');
                    $u('di-type', $type, U::Reference, $file, $el, ['area' => $area]);
                    self::objects($el, static fn (string $t, \DOMElement $n) => $u('di-object', $t, U::Reference, $file, $n, ['area' => $area]));
                    foreach (XmlService::children($el, 'plugin') as $pl) {
                        $methods = [];
                        $listeners = [];
                        $info = $index->get(ltrim($pl->getAttribute('type'), '\\'));
                        foreach ($info?->node->getMethods() ?? [] as $m) {
                            if (preg_match('~^(before|after|around)([A-Z]\w*)$~', $m->name->toString(), $mm) === 1) {
                                $methods[] = lcfirst($mm[2]);
                                $listeners[lcfirst($mm[2])][$m->name->toString()] = \CodeSurface\Extractor\PhpApi\Signature::of($m) + ['returns_result' => self::returnsResult($m)];
                            }
                        }
                        $u('plugin', $type, U::Override, $file, $pl, ['methods' => array_values(array_unique($methods)), 'listeners' => $listeners, 'plugin' => ltrim(trim($pl->getAttribute('type')), '\\')]);
                    }
                    foreach (XmlService::children($el, 'arguments') as $args) {
                        foreach (XmlService::children($args, 'argument') as $arg) {
                            $u('di-argument', $type . '/' . $arg->getAttribute('name'), U::Reference, $file, $arg, ['area' => $area]);
                        }
                    }
                }
            }
        }
        foreach ($xml->moduleFiles('~^etc/(?:[a-z_]+/)?events\.xml$~') as $file) {
            $doc = $xml->load($file);
            foreach ($doc->ok() ? XmlService::children($doc->dom->documentElement, 'event') : [] as $ev) {
                $u('observer', $ev->getAttribute('name'), U::Listen, $file, $ev, ['area' => $xml->area($file) ?? 'global', 'observers' => array_map(static fn ($o) => $o->getAttribute('name'), XmlService::children($ev, 'observer'))]);
            }
        }
        foreach ($xml->moduleFiles('~^view/[a-z_]+/layout/[^/]+\.xml$~') as $file) {
            $doc = $xml->load($file);
            $area = (string) $xml->area($file);
            if (!$doc->ok()) {
                continue;
            }
            $u('layout-handle', $area . '/' . basename($file, '.xml'), U::Reference, $file, $doc->dom->documentElement);
            $handles = [basename($file, '.xml')];
            foreach ($doc->dom->getElementsByTagName('update') as $update) {
                $handles[] = $update->getAttribute('handle');
            }
            foreach ($doc->dom->getElementsByTagName('*') as $el) {
                /** @var \DOMElement $el */
                $name = $el->localName;
                if (in_array($name, ['referenceBlock', 'referenceContainer', 'remove'], true) && $el->hasAttribute('name')) {
                    $u('layout-reference', $el->getAttribute('name'), U::Reference, $file, $el, ['area' => $area, 'handles' => $handles]);
                } elseif ($name === 'move') {
                    $u('layout-reference', $el->getAttribute('element'), U::Reference, $file, $el, ['area' => $area, 'handles' => $handles]);
                    $u('layout-reference', $el->getAttribute('destination'), U::Reference, $file, $el, ['area' => $area, 'handles' => $handles]);
                } elseif ($name === 'update' && $el->hasAttribute('handle')) {
                    $u('layout-update', $area . '/' . $el->getAttribute('handle'), U::Reference, $file, $el);
                } elseif ($name === 'block') {
                    if ($el->hasAttribute('class')) {
                        $u('layout-class', $el->getAttribute('class'), U::Reference, $file, $el);
                    }
                    if ($el->hasAttribute('before') && $el->getAttribute('before') !== '-') {
                        $u('layout-reference', $el->getAttribute('before'), U::Reference, $file, $el, ['area' => $area, 'handles' => $handles]);
                    }
                    if ($el->hasAttribute('after') && $el->getAttribute('after') !== '-') {
                        $u('layout-reference', $el->getAttribute('after'), U::Reference, $file, $el, ['area' => $area, 'handles' => $handles]);
                    }
                }
                if ($el->hasAttribute('template') && str_contains($el->getAttribute('template'), '::')) {
                    $u('layout-template', $el->getAttribute('template'), U::Render, $file, $el, ['area' => $area]);
                }
                if (in_array($name, ['argument', 'item'], true) && ($el->getAttributeNS(self::XSI, 'type') ?: $el->getAttribute('xsi:type')) === 'object') {
                    $u('layout-argument', trim($el->textContent), in_array($el->getAttribute('name'), $components, true) ? U::Render : U::Reference, $file, $el);
                }
            }
        }
        foreach ($xml->moduleFiles('~^etc/adminhtml/system\.xml$~') as $file) {
            $doc = $xml->load($file);
            foreach ($doc->ok() ? $doc->dom->getElementsByTagName('section') : [] as $sec) {
                $u('system-xml', 'section:' . $sec->getAttribute('id'), U::Reference, $file, $sec);
                foreach (XmlService::children($sec, 'group') as $g) {
                    $u('system-xml', 'group:' . $sec->getAttribute('id') . '/' . $g->getAttribute('id'), U::Reference, $file, $g);
                }
            }
        }
        foreach (\CodeSurface\Pack\Packs::active() as $pack) {
            $pack->xmlUsages($xml, $u);
        }
        // tables of other modules: extended with a part of its own, or the target of a foreign key
        foreach ($xml->moduleFiles('~^etc/db_schema\.xml$~') as $file) {
            $doc = $xml->load($file);
            foreach ($doc->ok() ? XmlService::children($doc->dom->documentElement, 'table') : [] as $table) {
                if (!\CodeSurface\Extractor\DbSchema\DbSchemaExtractor::creates($table)) {
                    $u('db-table', $table->getAttribute('name'), U::Override, $file, $table);
                }
                foreach (XmlService::children($table, 'constraint') as $c) {
                    if ($c->hasAttribute('referenceTable') && $c->getAttribute('referenceTable') !== $table->getAttribute('name')) {
                        $u('db-column', $c->getAttribute('referenceTable') . '/' . $c->getAttribute('referenceColumn'), U::Reference, $file, $c);
                    }
                }
            }
        }
        $this->services($xml, $u);
        array_push($out, ...$this->graphQl($ctx, $xml));
        // an extension's routes.xml: a route it adds its module to, or declares
        foreach ($xml->moduleFiles('~^etc/[a-z_]+/routes\.xml$~') as $file) {
            $area = $xml->area($file);
            $doc = $xml->load($file);
            foreach ($doc->ok() && $area !== null ? XmlService::children($doc->dom->documentElement, 'router') : [] as $router) {
                foreach (XmlService::children($router, 'route') as $route) {
                    $front = XmlService::attr($route, 'frontName') ?? $route->getAttribute('id');
                    $modules = array_map(static fn (\DOMElement $m): string => $m->getAttribute('name'), XmlService::children($route, 'module'));
                    $u('routes-xml', "$area/$front", U::Override, $file, $route, ['modules' => $modules]);
                }
            }
        }
        return $out;
    }

    /**
     * Cron jobs, REST endpoints, permissions and queues: the classes that serve them, and names of other modules.
     *
     * @param \Closure(string, string, U, string, \DOMNode, array<string, mixed>=): void $u
     */
    private function services(XmlService $xml, \Closure $u): void
    {
        $roots = static function (string $regex) use ($xml): \Generator {
            foreach ($xml->moduleFiles($regex) as $file) {
                $doc = $xml->load($file);
                if ($doc->ok()) {
                    yield $file => $doc->dom->documentElement;
                }
            }
        };
        $method = static function (string $class, string $method, string $file, \DOMElement $el) use ($u): void {
            if (trim($class) !== '' && trim($method) !== '') {
                $u('config-method', trim($class) . '::' . trim($method), U::Call, $file, $el);
            }
        };
        $permission = static function (string $id, string $file, \DOMElement $el) use ($u): void {
            // `self` and `anonymous` in webapi.xml are no permissions of a module
            if (str_contains($id, '::')) {
                $u('acl-resource', $id, U::Reference, $file, $el);
            }
        };
        foreach ($roots('~^etc/crontab\.xml$~') as $file => $root) {
            foreach (XmlService::children($root, 'group') as $group) {
                foreach (XmlService::children($group, 'job') as $job) {
                    $class = trim($job->getAttribute('instance'));
                    $u('cron-job', Key::segment($group->getAttribute('id')) . '/' . Key::segment($job->getAttribute('name')), U::Override, $file, $job, ['class' => $class]);
                    $method($class, $job->getAttribute('method'), $file, $job);
                }
            }
        }
        foreach ($roots('~^etc/webapi\.xml$~') as $file => $root) {
            foreach (XmlService::children($root, 'route') as $route) {
                $service = XmlService::children($route, 'service')[0] ?? null;
                $class = trim($service?->getAttribute('class') ?? '');
                $u('webapi-route', WebApiExtractor::key($route), U::Override, $file, $route, ['class' => $class]);
                if ($service !== null) {
                    $method($class, $service->getAttribute('method'), $file, $service);
                }
                foreach ($route->getElementsByTagName('resource') as $r) {
                    $permission($r->getAttribute('ref'), $file, $r);
                }
            }
        }
        foreach ($roots('~^etc/acl\.xml$~') as $file => $root) {
            foreach ($root->getElementsByTagName('resource') as $r) {
                if (!AclExtractor::declares($r)) {
                    $permission($r->getAttribute('id'), $file, $r);
                }
            }
        }
        foreach ($roots('~^etc/adminhtml/menu\.xml$~') as $file => $root) {
            foreach ($root->getElementsByTagName('add') as $r) {
                $permission($r->getAttribute('resource'), $file, $r);
            }
        }
        foreach ($roots('~^etc/adminhtml/system\.xml$|^view/adminhtml/ui_component/[^/]+\.xml$~') as $file => $root) {
            foreach ([...$root->getElementsByTagName('resource'), ...$root->getElementsByTagName('aclResource')] as $r) {
                $permission(trim($r->textContent), $file, $r);
            }
        }
        foreach ($roots('~^view/adminhtml/layout/[^/]+\.xml$~') as $file => $root) {
            foreach ($root->getElementsByTagName('block') as $r) {
                $permission($r->getAttribute('aclResource'), $file, $r);
            }
        }
        foreach ($roots('~^etc/(?:communication|queue_consumer|queue_publisher|queue_topology|queue)\.xml$~') as $file => $root) {
            foreach ($root->getElementsByTagName('*') as $el) {
                /** @var \DOMElement $el */
                $topic = trim($el->getAttribute($el->localName === 'topic' ? 'name' : 'topic'));
                if ($topic !== '' && in_array($el->localName, ['topic', 'publisher', 'binding', 'broker'], true)) {
                    $u('queue-topic', $topic, $el->localName === 'binding' ? U::Reference : U::Override, $file, $el);
                }
                if ($el->localName === 'handler') {
                    $method($el->getAttribute('type'), $el->getAttribute('method'), $file, $el);
                } elseif (str_contains($el->getAttribute('handler'), '::')) {
                    [$class, $name] = explode('::', $el->getAttribute('handler'), 2);
                    $method($class, $name, $file, $el);
                }
            }
        }
    }

    /**
     * What a schema.graphqls adds to types of other modules, and the types it uses from them.
     *
     * @return list<RawUsage>
     */
    private function graphQl(ExtractionContext $ctx, XmlService $xml): array
    {
        $schemas = [];
        $own = ['Boolean' => true, 'Float' => true, 'ID' => true, 'Int' => true, 'String' => true];
        foreach ($xml->moduleFiles(GraphQlExtractor::FILES) as $file) {
            try {
                $schemas[$file] = (new SchemaParser())->parse($ctx->tree->read($file));
            } catch (SchemaError) {
                continue; // the extractor counts it
            }
            foreach ($schemas[$file] as $t) {
                $own[$t['name']] = true;
            }
        }
        $out = [];
        foreach ($schemas as $file => $types) {
            foreach ($types as $t) {
                if (!in_array($t['name'], ['Query', 'Mutation'], true)) {
                    $out[] = new RawUsage('graphql-type', $t['name'], U::Override, $file, $t['line']);
                }
                $uses = array_map(static fn (string $n): array => [$n, $t['line']], [...$t['implements'], ...$t['members']]);
                foreach ($t['fields'] as $f) {
                    if ($f['type'] === null) {
                        continue; // a value of an enum
                    }
                    $class = GraphQlExtractor::class($f['directives'], 'resolver') ?? '';
                    $out[] = new RawUsage('graphql-field', "{$t['name']}/{$f['name']}", U::Override, $file, $f['line'], ['class' => $class]);
                    if ($class !== '') {
                        $out[] = new RawUsage('config-method', "$class::resolve", U::Call, $file, $f['line']);
                    }
                    foreach ([$f['type'], ...array_column($f['args'], 'type')] as $type) {
                        $uses[] = [trim($type, '[]!'), $f['line']];
                    }
                }
                foreach ($uses as [$name, $line]) {
                    if (!isset($own[$name])) {
                        $out[] = new RawUsage('graphql-type', $name, U::Reference, $file, $line);
                    }
                }
            }
        }
        return $out;
    }

    /**
     * The objects a type's arguments name, in arrays too: each value is a class or a virtual type.
     *
     * @param \Closure(string, \DOMElement): void $found
     */
    private static function objects(\DOMElement $type, \Closure $found): void
    {
        foreach (XmlService::children($type, 'arguments') as $args) {
            foreach ([...$args->getElementsByTagName('argument'), ...$args->getElementsByTagName('item')] as $el) {
                if ($el->getAttributeNS(self::XSI, 'type') === 'object' && trim($el->textContent) !== '') {
                    $found($el->textContent, $el);
                }
            }
        }
    }
}
