<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\MagentoEvents;

use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Extractor\Extractor;
use CodeSurface\Extractor\Support\EventNames;
use CodeSurface\Extractor\Support\ItemCollector;
use CodeSurface\Package\PackageTree;
use CodeSurface\Parse\Php\CallArgs;
use CodeSurface\Parse\Php\ClassIndex;
use CodeSurface\Parse\Php\PhpParseService;
use CodeSurface\Parse\Xml\XmlService;
use CodeSurface\Snapshot\ExtractorRef;
use CodeSurface\Snapshot\Key;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\SourceLocation;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Observers from events.xml and Magento events dispatched through the event manager.
 */
final class MagentoEventsExtractor implements Extractor
{
    public const VERSION = 3; // 3: model events from $_eventPrefix (generation b5)
    /** Events AbstractModel dispatches as `$this->_eventPrefix . <suffix>` */
    private const MODEL_SUFFIXES = ['_load_before', '_load_after', '_save_before', '_save_after', '_save_commit_after', '_delete_before', '_delete_after', '_delete_commit_after', '_clear'];
    /** Events collections dispatch as `$this->_eventPrefix . <suffix>` */
    private const COLLECTION_SUFFIXES = ['_load_before', '_load_after'];
    private const MANAGER_TYPES = ['magento\\framework\\event\\managerinterface', 'magento\\framework\\event\\manager'];
    private const MANAGER_PROPERTIES = ['eventmanager', '_eventmanager'];

    public function id(): string
    {
        return 'magento-events';
    }

    public function kind(): Kind
    {
        return Kind::magentoEvents();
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
        $items = new ItemCollector(Kind::magentoEvents(), new ExtractorRef($this->id(), $this->version()));
        $this->observers($items, $context);
        $this->dispatches($items, $context);
        return $items->items();
    }

    private function observers(ItemCollector $items, ExtractionContext $context): void
    {
        $xml = $context->service(XmlService::class);
        foreach ($xml->moduleFiles('~^etc/(?:[a-z_]+/)?events\.xml$~') as $file) {
            $area = $xml->area($file);
            $doc = $xml->load($file);
            if ($area === null || !$doc->ok()) {
                $context->diagnostics->increment('xml_error');
                continue;
            }
            foreach (XmlService::children($doc->dom->documentElement, 'event') as $event) {
                $eventName = $event->getAttribute('name');
                foreach (XmlService::children($event, 'observer') as $obs) {
                    $key = "observer:$area/" . Key::segment($eventName) . '/' . Key::segment($obs->getAttribute('name'));
                    $loc = new SourceLocation($file, max(1, $obs->getLineNo()));
                    $instance = XmlService::attr($obs, 'instance');
                    $attrs = [
                        'instance' => $instance === null ? null : ltrim($instance, '\\'),
                        'method' => XmlService::attr($obs, 'method') ?? 'execute',
                        'disabled' => XmlService::bool($obs, 'disabled', false),
                        'shared' => XmlService::bool($obs, 'shared', true),
                    ];
                    if ($items->has($key)) {
                        $context->diagnostics->increment('duplicate_observer');
                        $items->replaceAttributes($key, $attrs);
                        $items->addSource($key, $loc);
                    } else {
                        $items->set($key, $attrs, $loc);
                    }
                }
            }
        }
    }

    private function dispatches(ItemCollector $items, ExtractionContext $context): void
    {
        $php = $context->service(PhpParseService::class);
        $index = $context->service(ClassIndex::class);
        $names = new EventNames($index);
        $finder = new NodeFinder();
        /** @var array<string, array{dispatchers: array<string, true>, sources: list<SourceLocation>}> $acc */
        $acc = [];
        foreach ($php->phpFiles() as $file) {
            $parsed = $php->parse($file);
            if (!$parsed->ok()) {
                continue;
            }
            /** @var list<Expr\MethodCall|Expr\NullsafeMethodCall> $calls */
            $calls = $finder->find($parsed->stmts, static fn (Node $n): bool => ($n instanceof Expr\MethodCall || $n instanceof Expr\NullsafeMethodCall)
                && $n->name instanceof Node\Identifier && $n->name->toLowerString() === 'dispatch' && CallArgs::of($n) !== []);
            foreach ($calls as $call) {
                $class = self::enclosing($call, Stmt\ClassLike::class);
                $function = self::enclosing($call, Stmt\ClassMethod::class) ?? self::enclosing($call, Stmt\Function_::class);
                $info = $class?->namespacedName !== null ? $index->get($class->namespacedName->toString()) : null;
                if (!$this->isEventManager($call->var, $class, $function)) {
                    $first = CallArgs::of($call)[0]->value;
                    if ($first instanceof Node\Scalar\String_ && !($call->var instanceof Expr\Variable && $call->var->name === 'this')) {
                        $context->diagnostics->increment('dispatch_unresolved_receiver');
                    }
                    continue;
                }
                $event = $names->resolve(CallArgs::of($call)[0]->value, $info);
                if ($event === null) {
                    $context->diagnostics->increment('dynamic_name');
                    continue;
                }
                $key = 'dispatch:' . Key::name($event);
                $where = $class?->namespacedName !== null
                    ? $class->namespacedName->toString() . '::' . ($function instanceof Stmt\ClassMethod ? $function->name->toString() : '?')
                    : ($function instanceof Stmt\Function_ && $function->namespacedName !== null ? $function->namespacedName->toString() : $file);
                $acc[$key]['dispatchers'][$where] = true;
                $acc[$key]['sources'][] = new SourceLocation($file, $call->getStartLine());
            }
            // version 3: a class declaring `protected $_eventPrefix = 'sales_order'` gets the model events
            // AbstractModel dispatches with that prefix (sales_order_save_after, …); collections the load events
            foreach ($finder->findInstanceOf($parsed->stmts, Stmt\Class_::class) as $class) {
                if ($class->namespacedName === null) {
                    continue;
                }
                foreach ($class->getProperties() as $prop) {
                    foreach ($prop->props as $p) {
                        if ($p->name->toString() !== '_eventPrefix' || !$p->default instanceof Node\Scalar\String_ || $p->default->value === '') {
                            continue;
                        }
                        $fq = $class->namespacedName->toString();
                        $isCollection = str_contains($fq, '\\Collection') || str_ends_with($fq, 'Collection')
                            || ($class->extends !== null && str_contains($class->extends->toString(), 'Collection'));
                        foreach ($isCollection ? self::COLLECTION_SUFFIXES : self::MODEL_SUFFIXES as $suffix) {
                            $key = 'dispatch:' . Key::name($p->default->value . $suffix);
                            $acc[$key]['dispatchers'][$fq . '::$_eventPrefix'] = true;
                            $acc[$key]['sources'][] = new SourceLocation($file, $p->getStartLine());
                        }
                    }
                }
            }
        }
        foreach ($acc as $key => $data) {
            $d = array_map('strval', array_keys($data['dispatchers']));
            sort($d, SORT_STRING);
            $items->set($key, ['dispatchers' => $d], ...$data['sources']);
        }
    }

    private function isEventManager(Expr $receiver, ?Stmt\ClassLike $class, ?Node $function): bool
    {
        if ($receiver instanceof Expr\MethodCall && $receiver->name instanceof Node\Identifier
            && $receiver->name->toLowerString() === 'geteventmanager') {
            return true;
        }
        if ($receiver instanceof Expr\PropertyFetch && $receiver->var instanceof Expr\Variable && $receiver->var->name === 'this'
            && $receiver->name instanceof Node\Identifier) {
            $prop = $receiver->name->toString();
            if (in_array(strtolower($prop), self::MANAGER_PROPERTIES, true)) {
                return true;
            }
            return $class !== null && $this->propertyIsManager($class, $prop);
        }
        if ($receiver instanceof Expr\Variable && is_string($receiver->name)
            && ($function instanceof Stmt\ClassMethod || $function instanceof Stmt\Function_)) {
            foreach ($function->params as $p) {
                if ($p->var instanceof Expr\Variable && $p->var->name === $receiver->name && self::isManagerType($p->type)) {
                    return true;
                }
            }
            // version 2: $eventManager = $objectManager->create(EventManagerInterface::class) (or ->get(...))
            foreach ((new NodeFinder())->findInstanceOf($function->stmts ?? [], Expr\Assign::class) as $assign) {
                $e = $assign->expr;
                if ($assign->var instanceof Expr\Variable && $assign->var->name === $receiver->name
                    && $e instanceof Expr\MethodCall && $e->name instanceof Node\Identifier && in_array($e->name->toLowerString(), ['create', 'get'], true)
                    && ($arg = CallArgs::of($e)[0]->value ?? null) instanceof Expr\ClassConstFetch && $arg->class instanceof Node\Name
                    && $arg->name instanceof Node\Identifier && $arg->name->toLowerString() === 'class' && self::isManagerType($arg->class)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function propertyIsManager(Stmt\ClassLike $class, string $prop): bool
    {
        foreach ($class->stmts as $stmt) {
            if ($stmt instanceof Stmt\Property) {
                foreach ($stmt->props as $p) {
                    if ($p->name->toString() === $prop && self::isManagerType($stmt->type)) {
                        return true;
                    }
                }
            }
            if ($stmt instanceof Stmt\ClassMethod && $stmt->name->toLowerString() === '__construct') {
                $typed = [];
                foreach ($stmt->params as $param) {
                    if ($param->var instanceof Expr\Variable && is_string($param->var->name) && self::isManagerType($param->type)) {
                        if ($param->isPromoted() && $param->var->name === $prop) {
                            return true;
                        }
                        $typed[$param->var->name] = true;
                    }
                }
                foreach ((new NodeFinder())->findInstanceOf($stmt->stmts ?? [], Expr\Assign::class) as $assign) {
                    if ($assign->var instanceof Expr\PropertyFetch && $assign->var->name instanceof Node\Identifier
                        && $assign->var->name->toString() === $prop && $assign->expr instanceof Expr\Variable
                        && is_string($assign->expr->name) && isset($typed[$assign->expr->name])) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    private static function isManagerType(?Node $type): bool
    {
        if ($type instanceof Node\NullableType) {
            return self::isManagerType($type->type);
        }
        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            foreach ($type->types as $t) {
                if (self::isManagerType($t)) {
                    return true;
                }
            }
            return false;
        }
        return $type instanceof Node\Name && in_array($type->toLowerString(), self::MANAGER_TYPES, true);
    }

    /**
     * @template T of Node
     * @param class-string<T> $class
     * @return T|null
     */
    private static function enclosing(Node $node, string $class): ?Node
    {
        $p = $node->getAttribute('parent');
        while ($p !== null && !$p instanceof $class) {
            $p = $p->getAttribute('parent');
        }
        return $p;
    }
}
