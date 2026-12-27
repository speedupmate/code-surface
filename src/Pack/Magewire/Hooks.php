<?php

declare(strict_types=1);

namespace CodeSurface\Pack\Magewire;

use CodeSurface\Pack\CheckedExtension;
use CodeSurface\Parse\Php\ClassIndex;
use CodeSurface\Parse\Php\ClassInfo;
use PhpParser\Node;
use PhpParser\Node\Stmt;

/** The update hooks (`updating`, `updated` and their per-property forms) of an extension's components, and its plugins on hooks. */
final class Hooks
{
    private const COMPONENT = 'magewirephp\magewire\component';

    public function __construct(private readonly CheckedExtension $extension, private readonly ClassIndex $index)
    {
    }

    /** @return list<Hook> */
    public function all(): array
    {
        $out = [];
        foreach ($this->index->all() as $class) {
            if ($class->type !== 'class' || !$this->isComponent($class->fqcn)) {
                continue;
            }
            foreach ($this->methods($class, false) as [$method, $file]) {
                if (preg_match('~^(updating|updated)([A-Z0-9_]\w*)?$~', $method->name->toString(), $m) === 1 && $method->isPublic() && !$method->isStatic()) {
                    $out[] = new Hook($class->fqcn, $method, $file, $m[1], $m[2] ?? '', null);
                }
            }
        }
        foreach ($this->extension->plugins as $plugin) {
            $class = $this->index->get($plugin['plugin']);
            if ($class === null || !$this->isComponent($plugin['target'])) {
                continue;
            }
            foreach ($this->methods($class, true) as [$method, $file]) {
                if (preg_match('~^(before|around|after)(Updating|Updated)([A-Z0-9_]\w*)?$~', $method->name->toString(), $m) === 1 && $method->isPublic()) {
                    $out[] = new Hook($plugin['target'], $method, $file, lcfirst($m[2]), $m[3] ?? '', $m[1]);
                }
            }
        }
        return $out;
    }

    /** Whether Magewire's own compat code is switched on for the component: `#[HandleBackwardsCompatibility]` on its class. */
    public function optsIn(string $component): bool
    {
        foreach ([$this->index->get($component), ...($this->index->get($component) === null ? [] : $this->index->ancestors($component)['chain'])] as $class) {
            foreach ($class?->node->attrGroups ?? [] as $group) {
                foreach ($group->attrs as $attribute) {
                    if ($attribute->name->getLast() === 'HandleBackwardsCompatibility') {
                        $value = $attribute->args[0]->value ?? null;
                        return !$value instanceof Node\Expr\ConstFetch || $value->name->toLowerString() !== 'false';
                    }
                }
            }
        }
        return false;
    }

    /** Own class with a component among its ancestors, or a component of a checked package. */
    private function isComponent(string $fqcn): bool
    {
        $fqcn = ltrim($fqcn, '\\');
        $class = $this->index->get($fqcn) === null ? $fqcn : $this->index->ancestors($fqcn)['external'];
        return $class !== null && (strtolower($class) === self::COMPONENT || $this->extension->has('magewire', "component:$class"));
    }

    /** @return list<array{0: Stmt\ClassMethod, 1: string}> own methods and those of its own traits, with their file; $inherited: and of its own parents */
    private function methods(ClassInfo $class, bool $inherited): array
    {
        $out = [];
        $seen = [];
        $queue = [$class, ...($inherited ? $this->index->ancestors($class->fqcn)['chain'] : [])];
        while (($c = array_shift($queue)) !== null) {
            if (isset($seen[$c->fqcn])) {
                continue;
            }
            $seen[$c->fqcn] = true;
            foreach ($c->node->getMethods() as $m) {
                $out[$m->name->toLowerString()] ??= [$m, $c->file];
            }
            foreach ($c->traits as $t) {
                $trait = $this->index->get($t);
                if ($trait !== null) {
                    array_unshift($queue, $trait);
                }
            }
        }
        return array_values($out);
    }

    /**
     * Whether the component, its own parents or its own traits declare the property a hook is named after.
     *
     * @param bool $nested also for a hook named after a part of the property, as updatedAddressCity() of `$address`
     */
    public function declares(Hook $hook, bool $nested = false): bool
    {
        $class = $this->index->get($hook->component);
        $studly = $hook->property;
        if ($class === null) {
            return false;
        }
        $queue = [$class, ...$this->index->ancestors($class->fqcn)['chain']];
        $seen = [];
        while (($c = array_shift($queue)) !== null) {
            if (isset($seen[$c->fqcn])) {
                continue;
            }
            $seen[$c->fqcn] = true;
            foreach ($c->node->getProperties() as $p) {
                foreach ($p->props as $prop) {
                    $name = self::plain($prop->name->toString());
                    if ($studly !== '' && ($name === self::plain($studly) || ($nested && str_starts_with(self::plain($studly), $name)))) {
                        return true;
                    }
                }
            }
            array_push($queue, ...array_filter(array_map($this->index->get(...), $c->traits)));
        }
        return false;
    }

    public static function plain(string $name): string
    {
        return strtolower(str_replace('_', '', $name));
    }

    /**
     * Every node of a method body, without the functions and classes inside it: their returns are not the method's.
     *
     * @param array<Node> $nodes
     * @param \Closure(Node): void $visit
     */
    public static function walk(array $nodes, \Closure $visit): void
    {
        foreach ($nodes as $n) {
            if ($n instanceof Node\FunctionLike || $n instanceof Stmt\ClassLike) {
                continue;
            }
            $visit($n);
            foreach ($n->getSubNodeNames() as $name) {
                $sub = $n->$name;
                self::walk(array_filter(is_array($sub) ? $sub : [$sub], static fn ($x): bool => $x instanceof Node), $visit);
            }
        }
    }
}
