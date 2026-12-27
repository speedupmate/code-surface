<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\PhpApi;

use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Extractor\Extractor;
use CodeSurface\Package\PackageTree;
use CodeSurface\Parse\Php\CallArgs;
use CodeSurface\Parse\Php\CanonicalPrinter;
use CodeSurface\Parse\Php\ClassIndex;
use CodeSurface\Parse\Php\DocblockMarkers;
use CodeSurface\Parse\Php\PhpParseService;
use CodeSurface\Snapshot\ExtractorRef;
use CodeSurface\Snapshot\Item;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\SourceLocation;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Class-likes, public/protected members, signatures, class aliases and functions.
 * Method bodies are never read for output; only class_alias() calls outside classes are inspected.
 */
final class PhpApiExtractor implements Extractor
{
    public const VERSION = 6; // 6: @deprecated only as a tag of its own, with its continuation lines and @see (b12); 5: native types over 200 characters as the list of their union members (b9); 2: @method members (b5); 3: doc_return_type from @return (b6); 4: element types kept, doc type also for array/iterable returns (b8)

    private CanonicalPrinter $printer;
    private ExtractorRef $ref;
    /** @var array<string, Item> */
    private array $items = [];
    private ExtractionContext $context;

    public function id(): string
    {
        return 'php-api';
    }

    public function kind(): Kind
    {
        return Kind::phpApi();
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
        $this->printer = new CanonicalPrinter();
        $this->ref = new ExtractorRef($this->id(), $this->version());
        $this->items = [];
        $this->context = $context;
        $php = $context->service(PhpParseService::class);
        $finder = new NodeFinder();
        foreach ($php->phpFiles() as $file) {
            $parsed = $php->parse($file);
            if (!$parsed->ok()) {
                $context->diagnostics->increment('parse_error');
                continue;
            }
            $this->uses = [];
            foreach ($finder->findInstanceOf($parsed->stmts, Stmt\Use_::class) as $use) {
                if ($use->type === Stmt\Use_::TYPE_NORMAL) {
                    foreach ($use->uses as $u) {
                        $this->uses[strtolower($u->getAlias()->toString())] = $u->name->toString();
                    }
                }
            }
            foreach ($finder->findInstanceOf($parsed->stmts, Stmt\GroupUse::class) as $group) {
                foreach ($group->uses as $u) {
                    $this->uses[strtolower($u->getAlias()->toString())] = $group->prefix->toString() . '\\' . $u->name->toString();
                }
            }
            foreach ($finder->findInstanceOf($parsed->stmts, Stmt\ClassLike::class) as $class) {
                if ($class->namespacedName !== null) {
                    $this->classLike($file, $class);
                }
            }
            foreach ($finder->findInstanceOf($parsed->stmts, Stmt\Function_::class) as $fn) {
                $this->function($file, $fn);
            }
            foreach ($finder->findInstanceOf($parsed->stmts, Node\Expr\FuncCall::class) as $call) {
                $this->classAlias($file, $call);
            }
        }
        return array_values($this->items);
    }

    private function classLike(string $file, Stmt\ClassLike $node): void
    {
        $fqcn = $node->namespacedName->toString();
        $doc = DocblockMarkers::of($node, $node->attrGroups);
        $extends = match (true) {
            $node instanceof Stmt\Class_ => $node->extends !== null ? [$node->extends->toString()] : [],
            $node instanceof Stmt\Interface_ => self::names($node->extends),
            default => [],
        };
        $this->add("class:$fqcn", $file, $node->name ?? $node, $node, [
            'type' => ClassIndex::typeOf($node),
            'abstract' => $node instanceof Stmt\Class_ && $node->isAbstract(),
            'final' => $node instanceof Stmt\Class_ && $node->isFinal(),
            'readonly' => $node instanceof Stmt\Class_ && $node->isReadonly(),
            'extends' => $extends,
            'implements' => $node instanceof Stmt\Class_ || $node instanceof Stmt\Enum_ ? self::names($node->implements) : [],
            'traits' => self::traits($node),
            'enum_backing' => $node instanceof Stmt\Enum_ && $node->scalarType !== null ? $node->scalarType->toString() : null,
            'php_attributes' => $this->printer->attributes($node->attrGroups),
            ...$doc,
        ]);
        $this->magicMethods($fqcn, $file, $node);
        $isInterface = $node instanceof Stmt\Interface_;
        foreach ($node->stmts as $stmt) {
            if ($stmt instanceof Stmt\ClassMethod) {
                if ($stmt->isPrivate()) {
                    continue;
                }
                $this->add("method:$fqcn::{$stmt->name->toString()}", $file, $stmt->name, $stmt, [
                    'visibility' => $stmt->isProtected() ? 'protected' : 'public',
                    'static' => $stmt->isStatic(),
                    'final' => $stmt->isFinal(),
                    'abstract' => $stmt->isAbstract(),
                    'by_ref_return' => $stmt->byRef,
                    'params' => Signature::params($stmt->params, $this->printer, true),
                    'return_type' => $this->printer->typeCapped($stmt->returnType),
                    'php_attributes' => $this->printer->attributes($stmt->attrGroups),
                    'magic' => false,
                    'doc_return_type' => self::wantsDocReturn($this->printer->type($stmt->returnType)) ? $this->docReturn($stmt, $fqcn) : null,
                    ...DocblockMarkers::of($stmt, $stmt->attrGroups),
                ]);
                if ($stmt->name->toLowerString() === '__construct') {
                    foreach ($stmt->params as $param) {
                        if ($param->isPromoted() && !$param->isPrivate() && $param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                            $this->add("property:$fqcn::\${$param->var->name}", $file, $param->var, null, [
                                'visibility' => $param->isProtected() ? 'protected' : 'public',
                                'static' => false,
                                'readonly' => $param->isReadonly() || ($node instanceof Stmt\Class_ && $node->isReadonly()),
                                'type' => $this->printer->typeCapped($param->type),
                                'default' => null,
                                'has_default' => false,
                                'hooks' => self::hooks($param->hooks),
                                ...DocblockMarkers::of($param, $param->attrGroups),
                            ]);
                        }
                    }
                }
            } elseif ($stmt instanceof Stmt\ClassConst) {
                if ($stmt->isPrivate() && !$isInterface) {
                    continue;
                }
                foreach ($stmt->consts as $const) {
                    $this->add("const:$fqcn::{$const->name->toString()}", $file, $const->name, null, [
                        'visibility' => $stmt->isProtected() ? 'protected' : 'public',
                        'final' => $stmt->isFinal(),
                        'type' => $this->printer->typeCapped($stmt->type),
                        'value' => $this->printer->expr($const->value),
                        ...DocblockMarkers::of($stmt, $stmt->attrGroups),
                    ]);
                }
            } elseif ($stmt instanceof Stmt\EnumCase) {
                $this->add("case:$fqcn::{$stmt->name->toString()}", $file, $stmt->name, null, [
                    'value' => $this->printer->expr($stmt->expr),
                ]);
            } elseif ($stmt instanceof Stmt\Property) {
                if ($stmt->isPrivate()) {
                    continue;
                }
                foreach ($stmt->props as $prop) {
                    $this->add("property:$fqcn::\${$prop->name->toString()}", $file, $prop, null, [
                        'visibility' => $stmt->isProtected() ? 'protected' : 'public',
                        'static' => $stmt->isStatic(),
                        'readonly' => $stmt->isReadonly() || ($node instanceof Stmt\Class_ && $node->isReadonly()),
                        'type' => $this->printer->typeCapped($stmt->type),
                        'default' => $this->printer->expr($prop->default),
                        'has_default' => $prop->default !== null,
                        'hooks' => self::hooks($stmt->hooks),
                        ...DocblockMarkers::of($stmt, $stmt->attrGroups),
                    ]);
                }
            }
        }
    }

    private function function(string $file, Stmt\Function_ $fn): void
    {
        if ($fn->namespacedName === null) {
            return;
        }
        $this->add('function:' . $fn->namespacedName->toString(), $file, $fn->name, $fn, [
            'by_ref_return' => $fn->byRef,
            'params' => Signature::params($fn->params, $this->printer, true),
            'return_type' => $this->printer->typeCapped($fn->returnType),
            'php_attributes' => $this->printer->attributes($fn->attrGroups),
            ...DocblockMarkers::of($fn, $fn->attrGroups),
        ]);
    }

    private function classAlias(string $file, Node\Expr\FuncCall $call): void
    {
        if (!$call->name instanceof Node\Name || strtolower($call->name->getLast()) !== 'class_alias' || count($call->name->getParts()) !== 1) {
            return;
        }
        $args = CallArgs::of($call);
        $target = isset($args[0]) ? self::className($args[0]->value) : null;
        $alias = isset($args[1]) ? self::className($args[1]->value) : null;
        if ($target === null || $alias === null) {
            $map = AliasMapResolver::resolve($call);
            if ($map !== null) {
                foreach ($map as $mapAlias => $mapTarget) {
                    if (self::isClassName($mapAlias)) {
                        $this->add("alias:$mapAlias", $file, $call, null, ['target' => $mapTarget]);
                    }
                }
                return;
            }
        }
        if ($target === null || $alias === null || preg_match('~^[A-Za-z_\x80-\xff][\w\x80-\xff]*(\\\\[A-Za-z_\x80-\xff][\w\x80-\xff]*)*$~', $alias) !== 1) {
            $this->context->diagnostics->increment('class_alias_dynamic');
            return;
        }
        $this->add("alias:$alias", $file, $call, null, ['target' => $target]);
    }

    private static function isClassName(string $name): bool
    {
        return preg_match('~^[A-Za-z_\x80-\xff][\w\x80-\xff]*(\\\\[A-Za-z_\x80-\xff][\w\x80-\xff]*)*$~', $name) === 1;
    }

    private static function className(Node\Expr $e): ?string
    {
        if ($e instanceof Node\Scalar\String_) {
            return ltrim($e->value, '\\');
        }
        if ($e instanceof Node\Expr\ClassConstFetch && $e->class instanceof Node\Name && $e->name instanceof Node\Identifier
            && $e->name->toLowerString() === 'class' && !$e->class->isSpecialClassName()) {
            return $e->class->toString();
        }
        return null;
    }

    /** @param array<string, mixed> $attributes */
    /** @var array<string, string> lower-case alias => FQCN of the current file's `use` imports */
    private array $uses = [];

    /**
     * `@method` docblock tags: magic getters and setters of DataObject models (`@method string getCustomerEmail()`)
     * become method items marked `magic: true`, unless the class declares a real method of that name.
     */
    private function magicMethods(string $fqcn, string $file, Stmt\ClassLike $node): void
    {
        $doc = $node->getDocComment()?->getText() ?? '';
        if (!str_contains($doc, '@method')) {
            return;
        }
        $declared = [];
        foreach ($node->getMethods() as $m) {
            $declared[$m->name->toLowerString()] = true;
        }
        $namespace = str_contains($fqcn, '\\') ? substr($fqcn, 0, (int) strrpos($fqcn, '\\')) : '';
        \CodeSurface\Support\Regex::matchAll('~@method\s+(static\s+)?(?:([^\s(]+)\s+)?([A-Za-z_]\w*)\s*\(([^)]*)\)~', $doc, $all, PREG_SET_ORDER);
        foreach ($all as $m) {
            if (isset($declared[strtolower($m[3])])) {
                continue;
            }
            $params = [];
            foreach (array_filter(array_map('trim', explode(',', $m[4])), static fn (string $p): bool => $p !== '') as $p) {
                if (preg_match('~^(?:([^\s$]+)\s+)?(\.\.\.)?(&)?\$(\w+)(?:\s*=\s*(.+))?$~', $p, $pm) !== 1) {
                    continue;
                }
                $params[] = new \CodeSurface\Snapshot\Obj(['by_ref' => ($pm[3] ?? '') === '&', 'default' => isset($pm[5]) ? trim($pm[5]) : null, 'name' => $pm[4], 'promoted' => null,
                    'type' => ($pm[1] ?? '') === '' ? null : $this->docType($pm[1], $namespace), 'variadic' => ($pm[2] ?? '') === '...']);
            }
            $this->add("method:$fqcn::{$m[3]}", $file, $node->name ?? $node, null, [
                'visibility' => 'public',
                'static' => trim($m[1] ?? '') === 'static',
                'final' => false,
                'abstract' => false,
                'by_ref_return' => false,
                'params' => $params,
                'return_type' => ($m[2] ?? '') === '' ? null : $this->docType($m[2], $namespace),
                'php_attributes' => [],
                'api' => false,
                'deprecated' => null,
                'magic' => true,
                'doc_return_type' => null,
            ]);
        }
    }

    /**
     * The docblock `@return` type of a method without a native return type: core models often declare
     * `@return \\Magento\\Quote\\Model\\Quote` only in the docblock. Resolved like @method types; null when absent.
     */
    /** @return string|list<string>|null */
    private function docReturn(Stmt\ClassMethod $m, string $fqcn): string|array|null
    {
        $doc = $m->getDocComment()?->getText() ?? '';
        $tag = \CodeSurface\Parse\Php\DocTypes::returnTag($doc);
        if ($tag === null) {
            return null;
        }
        $namespace = str_contains($fqcn, '\\') ? substr($fqcn, 0, (int) strrpos($fqcn, '\\')) : '';
        return $this->docType($tag, $namespace);
    }

    /** A docblock type with names resolved like code, element types kept (`X[]`, `array<string, X>`). */
    /** @return string|list<string> a long type becomes a list of its classes and element types, none lost */
    private function docType(string $type, string $namespace): string|array
    {
        return \CodeSurface\Parse\Php\DocTypes::resolveCapped($type, $namespace, $this->uses) ?? 'mixed';
    }

    /** The docblock return type adds information when the native one is absent or only says array/iterable/Traversable. */
    private static function wantsDocReturn(?string $native): bool
    {
        return $native === null || preg_match('~^\??(array|iterable|\\?Traversable|\\?Iterator|\\?IteratorAggregate|\\?Generator)$~i', $native) === 1;
    }

    private function add(string $key, string $file, Node $lineNode, ?Node $endNode, array $attributes): void
    {
        if (isset($this->items[$key])) {
            $this->context->diagnostics->increment('duplicate');
            return;
        }
        $this->items[$key] = new Item(
            Kind::phpApi(),
            $key,
            $attributes,
            [new SourceLocation($file, max(1, $lineNode->getStartLine()), $endNode?->getEndLine())],
            $this->ref,
        );
    }

    /** @param list<Node\Name> $names @return list<string> */
    private static function names(array $names): array
    {
        return array_map(static fn (Node\Name $n): string => $n->toString(), $names);
    }

    /** @return list<string> */
    private static function traits(Stmt\ClassLike $node): array
    {
        $out = [];
        foreach ($node->stmts as $s) {
            if ($s instanceof Stmt\TraitUse) {
                foreach ($s->traits as $t) {
                    $out[] = $t->toString();
                }
            }
        }
        return $out;
    }

    /** @param list<Node\PropertyHook> $hooks @return list<string> */
    private static function hooks(array $hooks): array
    {
        return array_values(array_unique(array_map(static fn (Node\PropertyHook $h): string => $h->name->toLowerString(), $hooks)));
    }
}
