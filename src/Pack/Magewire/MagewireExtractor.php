<?php

declare(strict_types=1);

namespace CodeSurface\Pack\Magewire;

use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Extractor\Extractor;
use CodeSurface\Extractor\PhpApi\Signature;
use CodeSurface\Extractor\Support\EventNames;
use CodeSurface\Extractor\Support\ItemCollector;
use CodeSurface\Package\PackageTree;
use CodeSurface\Parse\Php\CallArgs;
use CodeSurface\Parse\Php\CanonicalPrinter;
use CodeSurface\Parse\Php\ClassIndex;
use CodeSurface\Parse\Php\ClassInfo;
use CodeSurface\Snapshot\ExtractorRef;
use CodeSurface\Snapshot\Key;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\SourceLocation;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * The browser-facing contract of Magewire components. Only call names and literal event
 * names are read from method bodies.
 */
final class MagewireExtractor implements Extractor
{
    public const VERSION = 1;
    public const OUT_VIAS = ['emit' => 0, 'emitUp' => 0, 'emitSelf' => 0, 'emitTo' => 1, 'dispatch' => 0, 'dispatchBrowserEvent' => 0];
    private const FRAMEWORK_PROPERTIES = ['listeners', 'uncallables', 'loader', 'queryString', 'rules', 'messages'];

    private CanonicalPrinter $printer;
    private ClassIndex $index;
    private ExtractionContext $context;

    public function id(): string
    {
        return 'magewire';
    }

    public function kind(): Kind
    {
        return Kind::from('magewire');
    }

    public function version(): int
    {
        return self::VERSION;
    }

    public function dependsOn(): array
    {
        return ['layout', 'php-api'];
    }

    public function extract(PackageTree $tree, ExtractionContext $context): iterable
    {
        $this->printer = new CanonicalPrinter();
        $this->index = $context->service(ClassIndex::class);
        $this->context = $context;
        $items = new ItemCollector(Kind::from('magewire'), new ExtractorRef($this->id(), $this->version()));
        $major = self::major($tree->metadata->requires['magewirephp/magewire'] ?? null);

        $bindings = [];
        foreach ($context->items('layout') as $item) {
            if (!str_starts_with($item->key, 'element:') || !isset($item->attributes['arguments'])) {
                continue;
            }
            $arg = $item->attributes['arguments']->values['magewire'] ?? null;
            if ($arg === null || $arg->values['type'] !== 'object' || $arg->values['value'] === null) {
                continue;
            }
            [$area, $handle, $opName] = explode('/', substr($item->key, strlen('element:')), 3);
            $name = (string) preg_replace('/~\d+$/', '', substr($opName, strpos($opName, ':') + 1));
            $bindings[strtolower($arg->values['value'])][] = "$area/$handle/$name";
        }

        $components = [];
        foreach ($this->index->all() as $fqcn => $info) {
            if ($info->type !== 'class') {
                continue;
            }
            $external = $this->index->ancestors($fqcn)['external'];
            $viaChain = $external !== null && ($external === 'Magewirephp\\Magewire\\Component' || str_starts_with($external, 'Magewirephp\\Magewire\\Component\\'));
            if ($viaChain || isset($bindings[strtolower($fqcn)])) {
                $components[$fqcn] = $info;
            }
        }
        foreach (array_keys($bindings) as $bound) {
            if ($this->index->get($bound) === null) {
                $context->diagnostics->increment('binding_external_class');
            }
        }
        if ($components !== [] && $major === null) {
            $context->diagnostics->increment('major_unknown', count($components));
        }

        foreach ($components as $fqcn => $info) {
            $this->component($items, $info, $major, $bindings[strtolower($fqcn)] ?? []);
        }
        return $items->items();
    }

    /** @param list<string> $bindings */
    private function component(ItemCollector $items, ClassInfo $info, ?int $major, array $bindings): void
    {
        $fqcn = $info->fqcn;
        /** @var Stmt\Class_ $node */
        $node = $info->node;
        $chain = [$info, ...$this->index->ancestors($fqcn)['chain']];

        $uncallables = [];
        $loader = [];
        $listeners = [];
        $listenerLoc = null;
        foreach (array_reverse($chain) as $c) {
            foreach ($this->propertyDefault($c, 'uncallables') as [$k, $v]) {
                if (is_string($v)) {
                    $uncallables[$v] = true;
                }
            }
            foreach ($this->propertyDefault($c, 'loader') as [$k, $v]) {
                $name = is_string($k) ? $k : (is_string($v) ? $v : null);
                if ($name !== null) {
                    $loader[$name] = true;
                }
            }
            $prop = $this->property($c, 'listeners');
            if ($prop !== null) {
                $default = $prop[1]->default;
                if (!$default instanceof Expr\Array_) {
                    $this->context->diagnostics->increment('listeners_dynamic');
                    continue;
                }
                foreach ($default->items as $item) {
                    $key = $item?->key instanceof Node\Scalar\String_ ? $item->key->value : null;
                    $val = $item?->value instanceof Node\Scalar\String_ ? $item->value->value : null;
                    if ($item === null || $val === null || ($item->key !== null && $key === null)) {
                        $this->context->diagnostics->increment('listeners_dynamic');
                        continue;
                    }
                    $listeners[$key ?? $val] = ['handler' => $val, 'via' => 'property', 'loc' => new SourceLocation($c->file, $item->getStartLine())];
                }
            }
        }

        $hooks = [];
        $methods = [];
        $properties = [];
        foreach ($chain as $c) {
            foreach ($c->node->stmts as $stmt) {
                if ($stmt instanceof Stmt\ClassMethod) {
                    $name = $stmt->name->toString();
                    if (LifecycleHooks::isHook($name, $major)) {
                        $hooks[$name] = true;
                    }
                    foreach ($stmt->attrGroups as $g) {
                        foreach ($g->attrs as $a) {
                            if (strcasecmp($a->name->getLast(), 'On') === 0 && ($ev = $a->args[0]->value ?? null) instanceof Node\Scalar\String_) {
                                $listeners[$ev->value] ??= ['handler' => $name, 'via' => 'attribute', 'loc' => new SourceLocation($c->file, $stmt->name->getStartLine())];
                            }
                        }
                    }
                    if (array_key_exists(strtolower($name), $methods) || !$stmt->isPublic() || $stmt->isStatic() || $stmt->isAbstract()
                        || str_starts_with($name, '__') || LifecycleHooks::isHook($name, $major) || isset($uncallables[$name])
                        || $this->hasAttribute($stmt->attrGroups, LifecycleHooks::NON_CALLABLE_ATTRIBUTES[$major ?? 3] ?? [])) {
                        $methods[strtolower($name)] ??= null;
                        continue;
                    }
                    $methods[strtolower($name)] = [$c, $stmt];
                } elseif ($stmt instanceof Stmt\Property && $stmt->isPublic() && !$stmt->isStatic()) {
                    foreach ($stmt->props as $p) {
                        $pn = $p->name->toString();
                        if (!in_array($pn, self::FRAMEWORK_PROPERTIES, true)) {
                            $properties[$pn] ??= [$c, $stmt, $p];
                        }
                    }
                }
            }
        }

        $bindings = array_values(array_unique($bindings));
        sort($bindings, SORT_STRING);
        $items->set("component:$fqcn", [
            'magewire_major' => $major,
            'abstract' => $node instanceof Stmt\Class_ && $node->isAbstract(),
            'extends' => $info->parent,
            'php_attributes' => $this->printer->attributes($node->attrGroups),
            'uncallables' => self::keys($uncallables),
            'loader' => self::keys($loader),
            'lifecycle_hooks' => self::keys($hooks),
            'layout_bindings' => $bindings,
        ], new SourceLocation($info->file, $node->name?->getStartLine() ?? $node->getStartLine(), $node->getEndLine()));

        foreach ($properties as $pn => [$c, $stmt, $p]) {
            $items->set("property:$fqcn::\$$pn", [
                'type' => $this->printer->type($stmt->type),
                'default' => $this->printer->expr($p->default),
                'php_attributes' => $this->printer->attributes($stmt->attrGroups),
                'declared_in' => $c->fqcn,
            ], new SourceLocation($c->file, $p->getStartLine()));
        }
        foreach ($methods as [$c, $stmt]) {
            if ($stmt === null) {
                continue;
            }
            $items->set("method:$fqcn::{$stmt->name->toString()}", [
                'params' => Signature::params($stmt->params, $this->printer),
                'return_type' => $this->printer->type($stmt->returnType),
                'php_attributes' => $this->printer->attributes($stmt->attrGroups),
                'declared_in' => $c->fqcn,
            ], new SourceLocation($c->file, $stmt->name->getStartLine(), $stmt->getEndLine()));
        }
        foreach ($listeners as $event => $l) {
            $items->set("listener:$fqcn@" . Key::name((string) $event), ['handler' => $l['handler'], 'via' => $l['via']], $l['loc']);
        }
        $this->outgoing($items, $info);
    }

    private function outgoing(ItemCollector $items, ClassInfo $info): void
    {
        $finder = new NodeFinder();
        foreach ($info->node->getMethods() as $method) {
            /** @var list<Expr\MethodCall> $calls */
            $calls = $finder->find($method->stmts ?? [], static fn (Node $n): bool => $n instanceof Expr\MethodCall
                && $n->var instanceof Expr\Variable && $n->var->name === 'this'
                && $n->name instanceof Node\Identifier && array_key_exists($n->name->toString(), self::OUT_VIAS));
            foreach ($calls as $call) {
                $via = $call->name->toString();
                $arg = CallArgs::of($call)[self::OUT_VIAS[$via]]->value ?? null;
                $event = $arg === null ? null : (new EventNames($this->index))->resolve($arg, $info);
                if ($event === null) {
                    $this->context->diagnostics->increment('dynamic_event');
                    continue;
                }
                $key = "out:{$info->fqcn}@$via:" . Key::name($event);
                $loc = new SourceLocation($info->file, $call->getStartLine());
                $items->has($key) ? $items->addSource($key, $loc) : $items->set($key, [], $loc);
            }
        }
    }

    /** @return array{0: ClassInfo, 1: Node\PropertyItem}|null */
    private function property(ClassInfo $c, string $name): ?array
    {
        foreach ($c->node->stmts as $stmt) {
            if ($stmt instanceof Stmt\Property) {
                foreach ($stmt->props as $p) {
                    if ($p->name->toString() === $name) {
                        return [$c, $p];
                    }
                }
            }
        }
        return null;
    }

    /** @return list<array{0: int|string|null, 1: mixed}> literal key/value pairs of an array property default */
    private function propertyDefault(ClassInfo $c, string $name): array
    {
        $p = $this->property($c, $name);
        if ($p === null || !$p[1]->default instanceof Expr\Array_) {
            if ($p !== null && $p[1]->default !== null && !$p[1]->default instanceof Expr\ConstFetch) {
                $this->context->diagnostics->increment($name . '_dynamic');
            }
            return [];
        }
        $out = [];
        foreach ($p[1]->default->items as $item) {
            if ($item === null) {
                continue;
            }
            $k = $item->key instanceof Node\Scalar\String_ ? $item->key->value : ($item->key instanceof Node\Scalar\Int_ ? $item->key->value : null);
            $v = $item->value instanceof Node\Scalar\String_ ? $item->value->value : null;
            $out[] = [$k, $v];
        }
        return $out;
    }

    /** @param list<Node\AttributeGroup> $groups @param list<string> $names */
    private function hasAttribute(array $groups, array $names): bool
    {
        foreach ($groups as $g) {
            foreach ($g->attrs as $a) {
                if (in_array($a->name->getLast(), $names, true)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Lowest major allowed by a composer constraint, e.g. "^1.13.3" => 1, "~3.7.2" => 3. */
    public static function major(?string $constraint): ?int
    {
        if ($constraint === null || \CodeSurface\Support\Regex::matchAll('~(?<![\d.])v?(\d+)(?:\.[\dx*]+)*~', $constraint, $m) === 0) {
            return null;
        }
        return min(array_map('intval', $m[1]));
    }

    /** @param array<string, true> $set @return list<string> */
    private static function keys(array $set): array
    {
        $k = array_map('strval', array_keys($set));
        sort($k, SORT_STRING);
        return $k;
    }
}
