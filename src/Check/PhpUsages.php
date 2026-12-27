<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Diff\Usage as U;
use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Extractor\PhpApi\Signature;
use CodeSurface\Extractor\Support\EventNames;
use CodeSurface\Parse\Php\CallArgs;
use CodeSurface\Parse\Php\ClassIndex;
use CodeSurface\Parse\Php\PhpParseService;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Raw PHP usages of an extension: class relations, calls, references, what the rule packs find,
 * config path and template id literals. Classes declared by the extension itself are not reported.
 */
final class PhpUsages
{
    private const SPECIAL = ['self', 'static', 'parent'];
    private const SCALARS = ['int', 'string', 'bool', 'float', 'array', 'mixed', 'void', 'null', 'callable', 'iterable', 'object', 'never', 'false', 'true'];
    /** Calls whose string argument is a URL route, not a config path. */
    private const URL_CALLS = ['setpath', 'geturl', '_redirect', 'redirect', 'seturl', 'getrouteurl', '_forward', 'forward', 'setredirect', 'getdirecturl', 'redirectto'];
    /** Parameter and method names whose string default or return value is a URL route. */
    private const URL_NAME = '~(url|route|redirect)~i';

    /** @return list<RawUsage> */
    public function extract(ExtractionContext $ctx): array
    {
        $this->untyped = [];
        $php = $ctx->service(PhpParseService::class);
        $index = $ctx->service(ClassIndex::class);
        $own = static fn (string $fqcn): bool => $index->get($fqcn) !== null;
        $finder = new NodeFinder();
        $out = [];
        $add = static function (string $how, string $target, U $u, string $file, Node $n, array $extra = []) use (&$out, $own): void {
            $class = explode('::', $target)[0];
            if ($class === '' || $own($class)) {
                return;
            }
            $out[] = new RawUsage($how, ltrim($target, '\\'), $u, $file, max(1, $n->getStartLine()), $extra);
        };
        foreach ([...$php->phpFiles(), ...$ctx->tree->filesMatching('~\.phtml$~')] as $file) {
            $parsed = $php->parse($file);
            if (!$parsed->ok()) {
                continue;
            }
            $template = str_ends_with($file, '.phtml');
            $ignored = self::ignoredResults($parsed->stmts, $finder);
            foreach ($finder->findInstanceOf($parsed->stmts, Stmt\ClassLike::class) as $class) {
                if ($class->namespacedName === null) {
                    continue;
                }
                $methods = [];
                foreach ($class->getMethods() as $m) {
                    $methods[] = $m->name->toString();
                }
                $signatures = self::signatures($class, $index);
                if ($class instanceof Stmt\Class_ && $class->extends !== null) {
                    $add('extends', $class->extends->toString(), U::Override, $file, $class->extends, ['methods' => $methods, 'signatures' => $signatures]);
                }
                $ifaces = $class instanceof Stmt\Class_ || $class instanceof Stmt\Enum_ ? $class->implements : ($class instanceof Stmt\Interface_ ? $class->extends : []);
                foreach ($ifaces as $i) {
                    $add('implements', $i->toString(), U::Override, $file, $i, ['methods' => $methods, 'signatures' => $signatures]);
                }
                $this->members($class, $file, $add, $index, $ctx, $ignored);
            }
            if ($template) {
                // a template is read as the body of one method, of a class that is not known: its variables get their types from
                // `@var`, and from what they are assigned
                $body = new Stmt\Class_('Template', ['stmts' => [new Stmt\ClassMethod('render', ['stmts' => $parsed->stmts])]]);
                $body->namespacedName = new Node\Name('Template');
                $this->members($body, $file, $add, $index, $ctx, $ignored);
            }
            $urlStrings = self::urlStrings($parsed->stmts, $finder);
            foreach ($finder->find($parsed->stmts, static fn (Node $n): bool => true) as $n) {
                if ($n instanceof Expr\New_ && $n->class instanceof Node\Name && !in_array($n->class->toLowerString(), self::SPECIAL, true)) {
                    $add('new', $n->class->toString(), U::Call, $file, $n);
                } elseif ($n instanceof Expr\StaticCall && $n->class instanceof Node\Name && $n->name instanceof Node\Identifier && !in_array($n->class->toLowerString(), self::SPECIAL, true)) {
                    $add('static-call', $n->class->toString() . '::' . $n->name->toString(), U::Call, $file, $n, self::call($n, $ignored));
                } elseif ($n instanceof Expr\ClassConstFetch && $n->class instanceof Node\Name && $n->name instanceof Node\Identifier && !in_array($n->class->toLowerString(), self::SPECIAL, true)) {
                    $c = $n->name->toLowerString() === 'class' ? $n->class->toString() : $n->class->toString() . '::' . $n->name->toString();
                    $add($n->name->toLowerString() === 'class' ? 'class-ref' : 'const', $c, U::Call, $file, $n);
                } elseif ($n instanceof Expr\Instanceof_ && $n->class instanceof Node\Name) {
                    $add('class-ref', $n->class->toString(), U::Call, $file, $n);
                } elseif ($n instanceof Stmt\Catch_) {
                    foreach ($n->types as $t) {
                        $add('class-ref', $t->toString(), U::Call, $file, $t);
                    }
                } elseif ($n instanceof Node\Param || $n instanceof Stmt\Property || $n instanceof Stmt\ClassMethod || $n instanceof Stmt\Function_) {
                    $type = $n instanceof Stmt\ClassMethod || $n instanceof Stmt\Function_ ? $n->returnType : $n->type;
                    foreach (self::typeNames($type) as $t) {
                        $add('type-hint', $t, U::Call, $file, $n);
                    }
                } elseif ($n instanceof Expr\MethodCall && $n->name instanceof Node\Identifier && ($table = self::table($n)) !== null) {
                    $out[] = new RawUsage('db-table', $table, U::Reference, $file, $n->getStartLine());
                } elseif (($named = self::named($n)) !== null) {
                    $out[] = new RawUsage($named[0], $named[1], U::Reference, $file, $n->getStartLine());
                } elseif ($n instanceof Node\Scalar\String_ && !$template) {
                    if (preg_match('~^[a-z0-9_]+/[a-z0-9_]+/[a-z0-9_]+$~', $n->value) === 1) {
                        $out[] = new RawUsage('config-path', $n->value, U::Call, $file, $n->getStartLine(), isset($urlStrings[spl_object_id($n)]) ? ['url' => true] : []);
                    } elseif (preg_match('~^[A-Z][A-Za-z0-9]+_[A-Za-z0-9]+::[\w/.-]+\.phtml$~', $n->value) === 1) {
                        $out[] = new RawUsage('template-id', $n->value, U::Render, $file, $n->getStartLine());
                    }
                }
            }
        }
        return $out;
    }

    /**
     * A permission (`const ADMIN_RESOURCE = 'Vendor_Module::name'`, `isAllowed('Vendor_Module::name')`) or a queue topic (`publish('topic', …)`).
     *
     * @return array{0: string, 1: string}|null how and name
     */
    private static function named(Node $n): ?array
    {
        $permission = static fn (?Node $v): ?array => $v instanceof Node\Scalar\String_ && preg_match('~^\w+_\w+::\S+$~', $v->value) === 1 ? ['acl-resource', $v->value] : null;
        if ($n instanceof Stmt\ClassConst) {
            foreach ($n->consts as $c) {
                if ($c->name->toString() === 'ADMIN_RESOURCE') {
                    return $permission($c->value);
                }
            }
        } elseif ($n instanceof Expr\MethodCall && $n->name instanceof Node\Identifier) {
            $args = CallArgs::of($n);
            $first = ($args[0] ?? null)?->value;
            if (in_array($n->name->toLowerString(), ['isallowed', '_isallowed'], true)) {
                return $permission($first);
            }
            if ($n->name->toLowerString() === 'publish' && count($args) > 1 && $first instanceof Node\Scalar\String_ && preg_match('~^[\w.-]+$~', $first->value) === 1) {
                return ['queue-topic', $first->value];
            }
        }
        return null;
    }

    /** The table a call names: `getTable('quote')`, `getTableName('quote')`, `setMainTable('quote')` and a resource model's `_init('quote', 'entity_id')`. */
    private static function table(Expr\MethodCall $call): ?string
    {
        $args = CallArgs::of($call);
        $first = ($args[0] ?? null)?->value;
        $name = $call->name instanceof Node\Identifier ? $call->name->toLowerString() : '';
        return $first instanceof Node\Scalar\String_ && preg_match('~^[a-z][a-z0-9_]+$~', $first->value) === 1
            && (in_array($name, ['gettable', 'gettablename', 'setmaintable'], true) || ($name === '_init' && ($args[1] ?? null)?->value instanceof Node\Scalar\String_)) ? $first->value : null;
    }

    /**
     * The methods a class has from the extension's own code: its own, those of its traits and of its parents.
     *
     * @return array<string, array<string, mixed>> name in lower case => attributes as in a php-api item
     */
    private static function signatures(Stmt\ClassLike $class, ClassIndex $index): array
    {
        $out = [];
        $traits = static function (Stmt\ClassLike $node) use ($index): array {
            $names = array_merge([], ...array_map(static fn (Stmt\TraitUse $t): array => $t->traits, $node->getTraitUses()));
            return array_values(array_filter(array_map(static fn (Node\Name $n): ?Stmt\ClassLike => $index->get($n->toString())?->node, $names)));
        };
        $line = [$class, ...array_map(static fn (?\CodeSurface\Parse\Php\ClassInfo $c): ?Stmt\ClassLike => $c?->node, $index->ancestors((string) $class->namespacedName?->toString())['chain'])];
        foreach (array_filter($line) as $node) {
            foreach ([$node, ...$traits($node)] as $n) {
                foreach ($n->getMethods() as $m) {
                    $out[$m->name->toLowerString()] ??= Signature::of($m);
                }
            }
        }
        return $out;
    }

    /**
     * String literals used as URL routes: arguments of URL builder calls, defaults of `$…url/route/redirect…`
     * parameters, and values returned by `…url/route/redirect…()` methods. @return array<int, true> node ids
     */
    private static function urlStrings(array $stmts, NodeFinder $finder): array
    {
        $ids = [];
        foreach ($finder->find($stmts, static fn (Node $n): bool => $n instanceof Expr\MethodCall || $n instanceof Expr\StaticCall || $n instanceof Expr\FuncCall) as $call) {
            $name = $call->name instanceof Node\Identifier || $call->name instanceof Node\Name ? strtolower($call->name->toString()) : null;
            if ($name !== null && in_array($name, self::URL_CALLS, true)) {
                foreach (CallArgs::of($call) as $arg) {
                    if ($arg->value instanceof Node\Scalar\String_) {
                        $ids[spl_object_id($arg->value)] = true;
                    }
                }
            }
        }
        foreach ($finder->findInstanceOf($stmts, Node\Param::class) as $p) {
            if ($p->default instanceof Node\Scalar\String_ && $p->var instanceof Expr\Variable && is_string($p->var->name) && preg_match(self::URL_NAME, $p->var->name) === 1) {
                $ids[spl_object_id($p->default)] = true;
            }
        }
        foreach ($finder->findInstanceOf($stmts, Stmt\ClassMethod::class) as $m) {
            if (preg_match(self::URL_NAME, $m->name->toString()) !== 1) {
                continue;
            }
            foreach ($finder->findInstanceOf($m->stmts ?? [], Stmt\Return_::class) as $r) {
                if ($r->expr instanceof Node\Scalar\String_) {
                    $ids[spl_object_id($r->expr)] = true;
                }
            }
        }
        return $ids;
    }

    /**
     * Classes of the properties a class can use with `$this->`: its own and the non-private ones of its parents in the extension.
     * The declared type, else the one of the constructor parameter the property is set from, else the docblock's.
     *
     * @return array<string, string>
     */
    private function propertyTypes(Stmt\ClassLike $class, ClassIndex $index, PhpParseService $php): array
    {
        $out = [];
        $self = $index->get((string) $class->namespacedName?->toString());
        foreach ($self === null ? [] : [$self, ...$index->ancestors($self->fqcn)['chain']] as $c) {
            $mine = $c->node === $class;
            $declared = [];
            $documented = [];
            foreach ($c->node->getProperties() as $s) {
                foreach ($mine || !$s->isPrivate() ? $s->props : [] as $p) {
                    $declared[$p->name->toString()] = self::typeNames($s->type)[0] ?? null;
                    $documented[$p->name->toString()] = $s->type === null ? $this->documentedType($s->getDocComment()?->getText(), $c, $php) : null;
                }
            }
            $given = [];
            $constructor = $c->node->getMethod('__construct');
            foreach ($constructor === null ? [] : $constructor->params as $p) {
                if (!$p->var instanceof Expr\Variable || !is_string($p->var->name)) {
                    continue;
                }
                $given[$p->var->name] = self::typeNames($p->type)[0] ?? null;
                if ($p->isPromoted() && ($mine || !$p->isPrivate())) {
                    $declared[$p->var->name] = $given[$p->var->name];
                }
            }
            $set = [];
            foreach ((new NodeFinder())->findInstanceOf($constructor === null ? [] : $constructor->stmts ?? [], Expr\Assign::class) as $a) {
                $value = $a->expr instanceof Expr\BinaryOp\Coalesce ? $a->expr->left : $a->expr;
                if ($a->var instanceof Expr\PropertyFetch && $a->var->var instanceof Expr\Variable && $a->var->var->name === 'this'
                    && $a->var->name instanceof Node\Identifier && $value instanceof Expr\Variable && is_string($value->name)) {
                    $set[$a->var->name->toString()] ??= $given[$value->name] ?? null;
                }
            }
            foreach ($declared as $name => $type) {
                $out[$name] ??= $type ?? $set[$name] ?? $documented[$name] ?? null;
            }
        }
        return array_filter($out);
    }

    /** The class a property's `@var` names, when it names one. */
    private function documentedType(?string $doc, \CodeSurface\Parse\Php\ClassInfo $class, PhpParseService $php): ?string
    {
        if ($doc === null || preg_match('~@var\s+([^\s*]+)~', $doc, $m) !== 1) {
            return null;
        }
        $namespace = str_contains($class->fqcn, '\\') ? substr($class->fqcn, 0, (int) strrpos($class->fqcn, '\\')) : '';
        $classes = \CodeSurface\Parse\Php\DocTypes::classes(\CodeSurface\Parse\Php\DocTypes::resolve($m[1], $namespace, $this->usesOf($php, $class->file)));
        return count($classes) === 1 ? $classes[0] : null;
    }

    /** @return array<string, string> class => its method that returns an object of the class it is given */
    private function locators(): array
    {
        return $this->locators ??= \CodeSurface\Pack\Packs::merge(static fn (\CodeSurface\Pack\Pack $p): array => $p->locators());
    }

    /** @var array<string, string>|null */
    private ?array $locators = null;

    /** Calls whose result nothing uses. @return array<int, true> node ids */
    private static function ignoredResults(array $stmts, NodeFinder $finder): array
    {
        $ids = [];
        foreach ($finder->findInstanceOf($stmts, Stmt\Expression::class) as $s) {
            $ids[spl_object_id($s->expr)] = true;
        }
        return $ids;
    }

    /**
     * How a call uses the method: the number of arguments (null when they are unpacked or named) and whether it uses the result.
     *
     * @param array<int, true> $ignored
     * @return array{args: ?int, result: bool}
     */
    private static function call(Node $n, array $ignored): array
    {
        if (!$n instanceof Expr\MethodCall && !$n instanceof Expr\NullsafeMethodCall && !$n instanceof Expr\StaticCall) {
            return ['args' => null, 'result' => true];
        }
        $plain = array_filter($n->args, static fn (Node $a): bool => $a instanceof Node\Arg && !$a->unpack && $a->name === null);
        return ['args' => count($plain) === count($n->args) ? count($n->args) : null, 'result' => !isset($ignored[spl_object_id($n)])];
    }

    /**
     * Properties of `$this` that neither the class nor a parent of its own declares.
     *
     * @param list<?\CodeSurface\Parse\Php\ClassInfo> $line the class and its own parents
     */
    private function inheritedProperties(Stmt\ClassLike $class, string $external, array $line, string $file, callable $add): void
    {
        $declared = [];
        foreach ($line as $c) {
            if ($c === null) {
                continue;
            }
            foreach ($c->node->getProperties() as $p) {
                foreach ($p->props as $one) {
                    $declared[$one->name->toString()] = true;
                }
            }
            foreach ($c->node->getMethod('__construct')->params ?? [] as $p) {
                if ($p->isPromoted() && $p->var instanceof Expr\Variable && is_string($p->var->name)) {
                    $declared[$p->var->name] = true;
                }
            }
        }
        $ownName = static fn (Node $n): ?string => $n instanceof Expr\PropertyFetch && $n->var instanceof Expr\Variable && $n->var->name === 'this' && $n->name instanceof Node\Identifier ? $n->name->toString() : null;
        $finder = new NodeFinder();
        $written = [];
        foreach ($finder->findInstanceOf($class->getMethods(), Expr\Assign::class) as $a) {
            $written[(string) $ownName($a->var)] = true;
        }
        foreach ($finder->findInstanceOf($class->getMethods(), Expr\PropertyFetch::class) as $n) {
            $name = $ownName($n);
            if ($name !== null && !isset($declared[$name])) {
                $add('inherited-property', "$external::$name", U::Call, $file, $n, ['written' => isset($written[$name])]);
            }
        }
    }

    /**
     * Calls on $this and on typed variables, and what the rule packs find, inside one class.
     *
     * @param array<int, true> $ignored calls whose result nothing uses
     */
    private function members(Stmt\ClassLike $class, string $file, callable $add, ClassIndex $index, ExtractionContext $ctx, array $ignored): void
    {
        $fqcn = $class->namespacedName->toString();
        $external = $index->ancestors($fqcn)['external'];
        $propTypes = $this->propertyTypes($class, $index, $ctx->service(PhpParseService::class));
        $names = new EventNames($index);
        $packs = \CodeSurface\Pack\Packs::active();
        $packClass = new \CodeSurface\Pack\PhpClass($class, $external, $file, static fn (Expr $e): ?string => $names->resolve($e, $index->get($fqcn)), $add(...));
        foreach ($packs as $pack) {
            $pack->phpUsages($packClass);
        }
        $declared = [];
        foreach ([$index->get($fqcn), ...$index->ancestors($fqcn)['chain']] as $c) {
            foreach ($c?->node->getMethods() ?? [] as $dm) {
                $declared[$dm->name->toLowerString()] = true;
            }
        }
        if ($external !== null) {
            $this->inheritedProperties($class, $external, [$index->get($fqcn), ...$index->ancestors($fqcn)['chain']], $file, $add);
        }
        $php = $ctx->service(PhpParseService::class);
        foreach ($class->getMethods() as $m) {
            // `$x instanceof Y` narrows $x to Y in its block, its `&&` right side and after an early exit
            $narrowed = self::narrowings($m->stmts ?? []);
            /** @var array<string, list<string>> variable => classes it holds */
            $varTypes = [];
            /** @var array<string, list<string>> variable => element classes when it holds a typed list */
            $varElems = [];
            /** @var array<string, array{0: string, 1: list<string>}> variable => [root type, methods of the chain it was assigned from] */
            $varChains = [];
            /** @var array<int, true> inner calls of a chain already reported with its outermost call */
            $inChain = [];
            $own = static fn (string $c): bool => $index->get($c) !== null;
            // classes an expression evaluates to, when known at extraction; null otherwise
            $exprType = null;
            $exprType = function (?Expr $e) use (&$exprType, &$varTypes, &$propTypes, $narrowed, $fqcn, $index, $php, $own): ?array {
                if ($e === null) {
                    return null;
                }
                if ($e instanceof Expr\New_ && $e->class instanceof Node\Name) {
                    return [$e->class->toString()];
                }
                if ($e instanceof Expr\Variable && $e->name === 'this') {
                    return [$fqcn];
                }
                if ($e instanceof Expr\Variable && isset($narrowed[spl_object_id($e)])) {
                    return $narrowed[spl_object_id($e)];
                }
                if ($e instanceof Expr\Variable && is_string($e->name)) {
                    return $varTypes[$e->name] ?? null;
                }
                if ($e instanceof Expr\PropertyFetch && $e->var instanceof Expr\Variable && $e->var->name === 'this' && $e->name instanceof Node\Identifier) {
                    return isset($propTypes[$e->name->toString()]) ? [$propTypes[$e->name->toString()]] : null;
                }
                if ($e instanceof Expr\Ternary) {
                    // same type on both branches, or one of them null
                    $isNull = static fn (?Expr $x): bool => $x instanceof Expr\ConstFetch && $x->name->toLowerString() === 'null';
                    $a = $e->if ?? $e->cond;
                    $b = $e->else;
                    if ($isNull($a)) {
                        return $exprType($b);
                    }
                    if ($isNull($b)) {
                        return $exprType($a);
                    }
                    $ta = $exprType($a);
                    $tb = $exprType($b);
                    if ($ta !== null && $tb !== null) {
                        sort($ta);
                        sort($tb);
                        return $ta === $tb ? $ta : null;
                    }
                    return null;
                }
                if ($e instanceof Expr\StaticCall && $e->class instanceof Node\Name && $e->name instanceof Node\Identifier
                    && str_ends_with($e->class->toString(), 'ObjectManager') && $e->name->toLowerString() === 'getinstance') {
                    return [ltrim($e->class->toString(), '\\')];
                }
                if (($e instanceof Expr\MethodCall || $e instanceof Expr\NullsafeMethodCall) && $e->name instanceof Node\Identifier) {
                    $recv = $exprType($e->var) ?? [];
                    $name = $e->name->toLowerString();
                    $arg = CallArgs::of($e)[0]->value ?? null;
                    if (in_array($name, ['get', 'create'], true) && $arg instanceof Expr\ClassConstFetch && $arg->class instanceof Node\Name
                        && $arg->name instanceof Node\Identifier && $arg->name->toLowerString() === 'class'
                        && array_filter($recv, static fn (string $r): bool => (bool) preg_match('~ObjectManager(Interface)?$~', $r)) !== []) {
                        return [$arg->class->toString()];
                    }
                    if ($arg instanceof Expr\ClassConstFetch && $arg->class instanceof Node\Name && $arg->name instanceof Node\Identifier && $arg->name->toLowerString() === 'class'
                        && array_filter($recv, fn (string $r): bool => strtolower($this->locators()[ltrim($r, '\\')] ?? '') === $name) !== []) {
                        return [$arg->class->toString()];
                    }
                    $out = [];
                    foreach ($recv as $r) {
                        if ($own($r)) {
                            array_push($out, ...$this->ownReturn($index, $php, $r, $e->name->toString())['classes']);
                        }
                    }
                    return $out === [] ? null : array_values(array_unique($out));
                }
                return null;
            };
            // [root type, method names] of a call chain whose root has a known type, or null; steps through
            // the extension's own methods are followed here, so the chain starts at the first package call
            $chainOf = function (Expr $e) use (&$varTypes, &$varChains, &$propTypes, $narrowed, $external, &$declared, $exprType, $index, $php, $own, $fqcn): ?array {
                $methods = [];
                while ($e instanceof Expr\MethodCall || $e instanceof Expr\NullsafeMethodCall) {
                    if (!$e->name instanceof Node\Identifier) {
                        return null;
                    }
                    array_unshift($methods, $e->name->toString());
                    $e = $e->var;
                }
                if ($methods === []) {
                    return null;
                }
                $root = null;
                if ($e instanceof Expr\Variable && $e->name === 'this') {
                    $root = !isset($declared[strtolower($methods[0])]) ? $external : $fqcn;
                    if ($root === null) {
                        return null;
                    }
                } elseif ($e instanceof Expr\Variable && is_string($e->name) && isset($varChains[$e->name]) && !isset($narrowed[spl_object_id($e)])) {
                    return [$varChains[$e->name][0], [...$varChains[$e->name][1], ...$methods]];
                } else {
                    $root = ($exprType($e) ?? [])[0] ?? null;
                }
                while ($root !== null && $methods !== [] && $own($root)) {
                    $root = $this->ownReturn($index, $php, $root, array_shift($methods))['classes'][0] ?? null;
                }
                return $root === null ? null : [$root, $methods];
            };
            foreach ($m->params as $p) {
                if ($p->var instanceof Expr\Variable && is_string($p->var->name)) {
                    $types = self::typeNames($p->type);
                    $varTypes[$p->var->name] = $types;
                }
            }
            // an after-plugin's $result is what the intercepted method returns: after<Method>(Subject $subject, $result)
            // continues as the chain Subject::<method>(), typed from the subject's snapshot
            if (preg_match('~^after([A-Z]\w*)$~', $m->name->toString(), $am) === 1 && count($m->params) >= 2
                && ($subject = self::typeNames($m->params[0]->type)[0] ?? null) !== null && !$own($subject)
                && $m->params[1]->var instanceof Expr\Variable && is_string($m->params[1]->var->name) && self::typeNames($m->params[1]->type) === []) {
                $varChains[$m->params[1]->var->name] = [ltrim($subject, '\\'), [lcfirst($am[1])]];
                unset($varTypes[$m->params[1]->var->name]);
            }
            // what the elements of an iterated expression are: classes, or a chain ending in `[]`, or null
            $elementsOf = function (Expr $it) use (&$varElems, &$varChains, $exprType, $chainOf, $index, $php, $own): ?array {
                if ($it instanceof Expr\BinaryOp\Coalesce) {
                    $it = $it->left; // `$list ?? []`
                }
                if ($it instanceof Expr\Variable && is_string($it->name) && ($varElems[$it->name] ?? []) !== []) {
                    return ['types' => $varElems[$it->name]];
                }
                if (($it instanceof Expr\MethodCall || $it instanceof Expr\NullsafeMethodCall) && $it->name instanceof Node\Identifier) {
                    $elems = [];
                    foreach ($exprType($it->var) ?? [] as $r) {
                        if ($own($r)) {
                            array_push($elems, ...$this->ownReturn($index, $php, $r, $it->name->toString())['elements']);
                        }
                    }
                    if ($elems !== []) {
                        return ['types' => array_values(array_unique($elems))];
                    }
                }
                if ($it instanceof Expr\Variable && is_string($it->name) && isset($varChains[$it->name])) {
                    return ['chain' => [$varChains[$it->name][0], [...$varChains[$it->name][1], '[]']]];
                }
                if (($chain = $chainOf($it)) !== null && $chain[1] !== []) {
                    return ['chain' => [$chain[0], [...$chain[1], '[]']]];
                }
                return null;
            };
            $namespace = str_contains($fqcn, '\\') ? substr($fqcn, 0, (int) strrpos($fqcn, '\\')) : '';
            $uses = $this->usesOf($php, $file);
            $nodes = (new NodeFinder())->find($m->stmts ?? [], static fn (Node $n): bool => $n instanceof Expr\Assign || $n instanceof Expr\MethodCall
                || $n instanceof Expr\NullsafeMethodCall || $n instanceof Stmt\Catch_ || $n instanceof Stmt\Foreach_ || $n instanceof Expr\Closure
                || $n instanceof Expr\ArrowFunction || ($n instanceof Expr\FuncCall && $n->name instanceof Node\Name && isset(self::CALLBACK_ELEMENT[$n->name->toLowerString()]))
                || ($n instanceof Stmt && $n->getDocComment() !== null));
            foreach ($nodes as $n) {
                if ($n instanceof Stmt && !$n instanceof Stmt\Catch_ && !$n instanceof Stmt\Foreach_ || ($n instanceof Stmt\Foreach_ && $n->getDocComment() !== null)) {
                    // inline `/** @var X $name */`
                    $docs = implode("\n", array_map(static fn (\PhpParser\Comment $c): string => $c instanceof \PhpParser\Comment\Doc ? $c->getText() : '', $n->getComments()));
                    foreach (\CodeSurface\Parse\Php\DocTypes::varTags($docs) as $var => $type) {
                        $resolved = \CodeSurface\Parse\Php\DocTypes::resolve($type, $namespace, $uses);
                        $varTypes[$var] = \CodeSurface\Parse\Php\DocTypes::classes($resolved);
                        $varElems[$var] = \CodeSurface\Parse\Php\DocTypes::elements($resolved);
                    }
                    if (!$n instanceof Stmt\Foreach_) {
                        continue;
                    }
                }
                if ($n instanceof Stmt\Catch_) {
                    // catch (A | B $e): every class of the union
                    if ($n->var instanceof Expr\Variable && is_string($n->var->name)) {
                        $varTypes[$n->var->name] = array_map(static fn (Node\Name $t): string => $t->toString(), $n->types);
                    }
                    continue;
                }
                if ($n instanceof Expr\Closure || $n instanceof Expr\ArrowFunction) {
                    foreach ($n->params as $p) {
                        if ($p->var instanceof Expr\Variable && is_string($p->var->name) && self::typeNames($p->type) !== []) {
                            $varTypes[$p->var->name] = self::typeNames($p->type);
                        }
                    }
                    continue;
                }
                if ($n instanceof Stmt\Foreach_) {
                    if (!$n->valueVar instanceof Expr\Variable || !is_string($n->valueVar->name)) {
                        continue;
                    }
                    $v = $n->valueVar->name;
                    $el = $elementsOf($n->expr);
                    if (isset($el['types'])) {
                        $varTypes[$v] = $el['types'];
                        unset($varChains[$v]);
                    } elseif (isset($el['chain'])) {
                        // elements of a package method's result: resolved from the snapshots' element types
                        $varChains[$v] = $el['chain'];
                        unset($varTypes[$v]);
                    }
                    continue;
                }
                if ($n instanceof Expr\FuncCall) {
                    // array_map(fn ($x) => …, $list) and the like: the callback's untyped parameters receive the
                    // elements of the array; typed parameters keep their type (the closure comes later)
                    [$cbAt, $arrayAt, $paramsAt] = self::CALLBACK_ELEMENT[$n->name->toLowerString()];
                    $args = CallArgs::of($n);
                    $cb = $args[$cbAt]->value ?? null;
                    $mode = $args[2]->value ?? null;
                    if (!$cb instanceof Expr\Closure && !$cb instanceof Expr\ArrowFunction || !isset($args[$arrayAt])
                        || ($n->name->toLowerString() === 'array_filter' && $mode instanceof Expr\ConstFetch && $mode->name->toString() === 'ARRAY_FILTER_USE_KEY')) {
                        continue;
                    }
                    $el = $elementsOf($args[$arrayAt]->value);
                    foreach ($paramsAt as $i) {
                        $p = $cb->params[$i] ?? null;
                        if ($el === null || $p === null || !$p->var instanceof Expr\Variable || !is_string($p->var->name) || self::typeNames($p->type) !== []) {
                            continue;
                        }
                        if (isset($el['types'])) {
                            $varTypes[$p->var->name] = $el['types'];
                            unset($varChains[$p->var->name]);
                        } else {
                            $varChains[$p->var->name] = $el['chain'];
                            unset($varTypes[$p->var->name]);
                        }
                    }
                    continue;
                }
                if ($n instanceof Expr\Assign) {
                    if ($n->var instanceof Expr\Variable && is_string($n->var->name)) {
                        $name = $n->var->name;
                        if (($types = $exprType($n->expr)) !== null && $types !== []) {
                            $varTypes[$name] = $types;
                            unset($varChains[$name]);
                        } elseif (($chain = $chainOf(self::nonNull($n->expr))) !== null) {
                            if ($chain[1] === []) {
                                $varTypes[$name] = [$chain[0]];
                                unset($varChains[$name]);
                            } else {
                                $varChains[$name] = $chain;
                                unset($varTypes[$name]);
                            }
                        }
                    }
                    continue;
                }
                if (isset($inChain[spl_object_id($n)])) {
                    continue;
                }
                if (!$n->name instanceof Node\Identifier) {
                    continue;
                }
                $method = $n->name->toString();
                $recv = $n->var;
                if ($recv instanceof Expr\Variable && $recv->name === 'this') {
                    if ($n instanceof Expr\MethodCall || $n instanceof Expr\NullsafeMethodCall) {
                        foreach ($packs as $pack) {
                            $pack->ownCall($packClass, $method, $n);
                        }
                    }
                    if ($external !== null && !isset($declared[strtolower($method)])) {
                        $add('inherited-call', "$external::$method", U::Call, $file, $n, self::call($n, $ignored));
                    }
                    continue;
                }
                $types = $exprType($recv);
                if ($types !== null && $types !== []) {
                    foreach ($types as $type) {
                        $add('instance-call', "$type::$method", U::Call, $file, $n, self::call($n, $ignored));
                    }
                    continue;
                }
                if ($recv instanceof Expr\Variable && is_string($recv->name) && isset($varChains[$recv->name])) {
                    [$root, $methods] = $varChains[$recv->name];
                    $add('chained-call', $root . '::' . $methods[0], U::Call, $file, $n, ['then' => [...array_slice($methods, 1), $method]]);
                    continue;
                }
                if (($chain = $chainOf($n)) !== null && $chain[1] !== []) {
                    // outermost call of a chain: report the whole chain once, skip its inner calls (the root call is
                    // reported by its own typed receiver)
                    for ($inner = $n->var; $inner instanceof Expr\MethodCall || $inner instanceof Expr\NullsafeMethodCall; $inner = $inner->var) {
                        $chainedVar = $inner->var instanceof Expr\Variable && is_string($inner->var->name) && isset($varChains[$inner->var->name]);
                        if ($inner->var instanceof Expr\MethodCall || $inner->var instanceof Expr\NullsafeMethodCall || $chainedVar) {
                            $inChain[spl_object_id($inner)] = true;
                        }
                    }
                    if (count($chain[1]) === 1) {
                        $add('instance-call', $chain[0] . '::' . $chain[1][0], U::Call, $file, $n);
                    } else {
                        $add('chained-call', $chain[0] . '::' . $chain[1][0], U::Call, $file, $n, ['then' => array_slice($chain[1], 1)]);
                    }
                    continue;
                }
                $ctx->diagnostics->increment('untyped_calls');
                $this->untyped[] = ['file' => $file, 'line' => max(1, $n->getStartLine()), 'method' => $method, 'receiver' => self::receiverKind($recv)];
            }
        }
    }

    /**
     * Where `instanceof` narrows a variable: variable node id => classes, for the occurrences inside
     * `if ($x instanceof Y) { … }`, the right side of `$x instanceof Y && …`, the true branch of a ternary, the else
     * of `if (!$x instanceof Y) { … } else { … }`, and the rest of a statement list after
     * `if (!$x instanceof Y) { return; }` (or throw, continue, break, exit). An assignment to $x ends it; closures
     * start without narrowing (arrow functions keep it: they capture by value).
     *
     * @param array<Node> $stmts
     * @return array<int, list<string>>
     */
    private static function narrowings(array $stmts): array
    {
        $out = [];
        self::narrowList($stmts, [], $out);
        return $out;
    }

    /** @param array<Node> $stmts @param array<string, list<string>> $scope @param array<int, list<string>> $out */
    private static function narrowList(array $stmts, array $scope, array &$out): void
    {
        foreach ($stmts as $st) {
            self::narrowNode($st, $scope, $out);
            foreach (self::assignedVars($st) as $v) {
                unset($scope[$v]);
            }
            if ($st instanceof Stmt\If_ && $st->elseifs === [] && $st->else === null && self::exits($st->stmts)) {
                $scope = array_merge($scope, self::facts($st->cond, false));
            }
        }
    }

    /** @param array<string, list<string>> $scope @param array<int, list<string>> $out */
    private static function narrowNode(Node $n, array $scope, array &$out): void
    {
        if ($n instanceof Expr\Variable && is_string($n->name) && isset($scope[$n->name])) {
            $out[spl_object_id($n)] = $scope[$n->name];
            return;
        }
        if ($n instanceof Stmt\If_) {
            self::narrowNode($n->cond, $scope, $out);
            self::narrowList($n->stmts, array_merge($scope, self::facts($n->cond, true)), $out);
            foreach ($n->elseifs as $ei) {
                self::narrowNode($ei->cond, $scope, $out);
                self::narrowList($ei->stmts, array_merge($scope, self::facts($ei->cond, true)), $out);
            }
            if ($n->else !== null) {
                self::narrowList($n->else->stmts, $n->elseifs === [] ? array_merge($scope, self::facts($n->cond, false)) : $scope, $out);
            }
            return;
        }
        if ($n instanceof Expr\BinaryOp\BooleanAnd || $n instanceof Expr\BinaryOp\LogicalAnd) {
            self::narrowNode($n->left, $scope, $out);
            self::narrowNode($n->right, array_merge($scope, self::facts($n->left, true)), $out);
            return;
        }
        if ($n instanceof Expr\Ternary) {
            self::narrowNode($n->cond, $scope, $out);
            if ($n->if !== null) {
                self::narrowNode($n->if, array_merge($scope, self::facts($n->cond, true)), $out);
            }
            self::narrowNode($n->else, $scope, $out);
            return;
        }
        if ($n instanceof Expr\Closure || $n instanceof Stmt\Function_ || $n instanceof Stmt\ClassLike) {
            $scope = []; // a new variable scope
        }
        foreach ($n->getSubNodeNames() as $name) {
            $sub = $n->$name;
            if (is_array($sub)) {
                if ($sub !== [] && array_filter($sub, static fn ($x): bool => $x instanceof Stmt) !== []) {
                    self::narrowList($sub, $scope, $out);
                    continue;
                }
                foreach ($sub as $x) {
                    if ($x instanceof Node) {
                        self::narrowNode($x, $scope, $out);
                    }
                }
            } elseif ($sub instanceof Node) {
                self::narrowNode($sub, $scope, $out);
            }
        }
    }

    /**
     * Variables a condition proves to be instances: `$x instanceof Y` and `&&` of those when it holds ($true), or
     * `!$x instanceof Y` and `||` of those when it fails. @return array<string, list<string>>
     */
    private static function facts(Expr $cond, bool $true): array
    {
        if ($true && $cond instanceof Expr\Instanceof_ && $cond->expr instanceof Expr\Variable && is_string($cond->expr->name) && $cond->class instanceof Node\Name
            && !in_array($cond->class->toLowerString(), self::SPECIAL, true)) {
            return [$cond->expr->name => [$cond->class->toString()]];
        }
        if ($true && ($cond instanceof Expr\BinaryOp\BooleanAnd || $cond instanceof Expr\BinaryOp\LogicalAnd)) {
            return array_merge(self::facts($cond->left, true), self::facts($cond->right, true));
        }
        if (!$true && $cond instanceof Expr\BooleanNot) {
            return self::facts($cond->expr, true);
        }
        if (!$true && ($cond instanceof Expr\BinaryOp\BooleanOr || $cond instanceof Expr\BinaryOp\LogicalOr)) {
            return array_merge(self::facts($cond->left, false), self::facts($cond->right, false));
        }
        return [];
    }

    /** Whether a statement list always leaves its block: its last statement returns, throws, continues, breaks or exits. @param array<Node> $stmts */
    private static function exits(array $stmts): bool
    {
        $last = $stmts === [] ? null : $stmts[array_key_last($stmts)];
        return $last instanceof Stmt\Return_ || $last instanceof Stmt\Continue_ || $last instanceof Stmt\Break_
            || ($last instanceof Stmt\Expression && ($last->expr instanceof Expr\Throw_ || $last->expr instanceof Expr\Exit_));
    }

    /** Variables a statement assigns at its top level (`$x = …;`, `$x ??= …;`). @return list<string> */
    private static function assignedVars(Node $st): array
    {
        $e = $st instanceof Stmt\Expression ? $st->expr : null;
        return ($e instanceof Expr\Assign || $e instanceof Expr\AssignOp || $e instanceof Expr\AssignRef) && $e->var instanceof Expr\Variable && is_string($e->var->name)
            ? [$e->var->name] : [];
    }

    /**
     * Built-ins whose callback receives array elements: function => [callback arg, array arg, callback
     * parameters that get an element]. uksort is not here: its callback receives keys.
     */
    private const CALLBACK_ELEMENT = [
        'array_map' => [0, 1, [0]],
        'array_filter' => [1, 0, [0]],
        'array_walk' => [1, 0, [0]],
        'usort' => [1, 0, [0, 1]],
        'uasort' => [1, 0, [0, 1]],
        'array_reduce' => [1, 0, [1]],
    ];

    /** `$a ? $b : null`, `$a ? null : $b` and `$b ?? null` stand for $b when it is a chain. */
    private static function nonNull(Expr $e): Expr
    {
        $isNull = static fn (?Expr $x): bool => $x instanceof Expr\ConstFetch && $x->name->toLowerString() === 'null';
        if ($e instanceof Expr\Ternary && $e->if !== null) {
            return $isNull($e->else) ? $e->if : ($isNull($e->if) ? $e->else : $e);
        }
        if ($e instanceof Expr\BinaryOp\Coalesce && $isNull($e->right)) {
            return $e->left;
        }
        return $e;
    }

    /** @var list<array{file: string, line: int, method: string, receiver: string}> calls whose receiver could not be typed */
    public array $untyped = [];

    /** @var array<string, array<string, string>> file => `use` imports */
    private array $usesCache = [];

    /** @return array<string, string> */
    private function usesOf(PhpParseService $php, string $file): array
    {
        if (!isset($this->usesCache[$file])) {
            $parsed = $php->parse($file);
            $this->usesCache[$file] = $parsed->ok() ? \CodeSurface\Parse\Php\DocTypes::uses($parsed->stmts) : [];
        }
        return $this->usesCache[$file];
    }

    /**
     * What a method of the extension's own classes returns: classes from its native return type
     * (self/static as the declaring class, nullable stripped) or its docblock @return, and element classes of a
     * returned list (`X[]`, `array<K, X>`). Declared in the class or an own ancestor.
     *
     * @return array{classes: list<string>, elements: list<string>}
     */
    private function ownReturn(ClassIndex $index, PhpParseService $php, string $class, string $method): array
    {
        $info = $index->get($class);
        foreach ($info === null ? [] : [$info, ...$index->ancestors($class)['chain']] as $c) {
            if ($c === null) {
                continue;
            }
            foreach ($c->node->getMethods() as $dm) {
                if ($dm->name->toLowerString() !== strtolower($method)) {
                    continue;
                }
                $declaring = $c->fqcn;
                $namespace = str_contains($declaring, '\\') ? substr($declaring, 0, (int) strrpos($declaring, '\\')) : '';
                $classes = [];
                $type = $dm->returnType instanceof Node\NullableType ? $dm->returnType->type : $dm->returnType;
                foreach ($type instanceof Node\UnionType ? $type->types : [$type] as $t) {
                    if ($t instanceof Node\Name && in_array($t->toLowerString(), ['self', 'static'], true)) {
                        $classes[] = $declaring;
                    } elseif ($t !== null) {
                        array_push($classes, ...self::typeNames($t));
                    }
                }
                $elements = [];
                $tag = \CodeSurface\Parse\Php\DocTypes::returnTag($dm->getDocComment()?->getText());
                if ($tag !== null) {
                    $resolved = \CodeSurface\Parse\Php\DocTypes::resolve($tag, $namespace, $this->usesOf($php, $c->file));
                    if ($classes === []) {
                        foreach (\CodeSurface\Parse\Php\DocTypes::classes($resolved) as $dc) {
                            $classes[] = in_array(strtolower($dc), ['self', 'static'], true) ? $declaring : $dc;
                        }
                    }
                    $elements = \CodeSurface\Parse\Php\DocTypes::elements($resolved);
                }
                return ['classes' => array_values(array_unique($classes)), 'elements' => $elements];
            }
        }
        return ['classes' => [], 'elements' => []];
    }

    private static function receiverKind(Expr $recv): string
    {
        return match (true) {
            $recv instanceof Expr\Variable => 'variable',
            $recv instanceof Expr\PropertyFetch, $recv instanceof Expr\NullsafePropertyFetch, $recv instanceof Expr\StaticPropertyFetch => 'property',
            $recv instanceof Expr\MethodCall, $recv instanceof Expr\NullsafeMethodCall => 'method-call',
            $recv instanceof Expr\StaticCall => 'static-call',
            $recv instanceof Expr\FuncCall => 'function-call',
            $recv instanceof Expr\ArrayDimFetch => 'array-element',
            default => 'other',
        };
    }

    /** @return list<string> class names in a type */
    private static function typeNames(?Node $type): array
    {
        if ($type instanceof Node\NullableType) {
            return self::typeNames($type->type);
        }
        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            return array_merge(...array_map(self::typeNames(...), $type->types));
        }
        if ($type instanceof Node\Name && !in_array($type->toLowerString(), [...self::SPECIAL, ...self::SCALARS], true)) {
            return [$type->toString()];
        }
        return [];
    }
}
