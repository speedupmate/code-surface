<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Source\CodeSearch;
use CodeSurface\Source\VersionSource;
use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * What the compat modules a rule pack names do themselves with a method the extension intercepts or overrides, read from
 * their sources: a plugin of the module on that method, or code that looks the method up by its name, e.g. to call plugins
 * that Magento no longer calls. Whether that is enough for the extension only reading it can tell.
 */
final class CompatModules
{
    /** Calls that take the name of a method: to run its plugins, and to run or look up the method itself. */
    private const PLUGINS = ['getnext', '___callplugins'];
    private const METHOD = ['method_exists', 'is_callable', 'reflectionmethod', 'hasmethod', 'getmethod', 'call_user_func', 'call_user_func_array'];

    /** @var array<string, list<array{method: string, subject: ?string, for: string, line: int}>> file of a module => methods it handles */
    private array $files = [];

    /** @param \Closure(string): VersionSource $sources the source of a package */
    public function __construct(private readonly \Closure $sources)
    {
    }

    /**
     * @param array<string, string> $modules package => version
     * @return array{package: string, version: string, path: string, line: int}|null
     */
    public function handles(Finding $f, array $modules, NewVersion $new): ?array
    {
        $u = $f->usage;
        if ($f->severity() === 'additive' || $f->item['kind'] !== 'php-api' || preg_match('~^method:(.+)::(\w+)$~', $f->item['key'], $m) !== 1
            || ($u->plugin === [] && $u->own === null) || strtolower($m[2]) === '__construct') {
            return null;
        }
        [, $class, $method] = $m;
        foreach ($modules as $package => $version) {
            try {
                $source = ($this->sources)($package);
            } catch (\RuntimeException) {
                continue;
            }
            if (!$source instanceof CodeSearch) {
                continue;
            }
            $paths = [];
            foreach ([$method, 'before' . ucfirst($method), 'around' . ucfirst($method), 'after' . ucfirst($method)] as $word) {
                array_push($paths, ...$source->filesWith($package, $version, $word));
            }
            foreach (array_unique($paths) as $path) {
                if (preg_match('~(^|/)tests?/~i', $path) === 1) {
                    continue;
                }
                foreach ($this->files["$package $version $path"] ??= self::handled((string) $source->code($package, $version, $path)) as $h) {
                    if (strcasecmp($h['method'], $method) === 0 && in_array($h['for'], ['both', $u->plugin === [] ? 'override' : 'plugin'], true) && ($h['subject'] === null || $new->isA($u->receiver ?? $class, $h['subject']) === true || $new->isA($class, $h['subject']) === true)) {
                        return ['package' => $package, 'version' => $version, 'path' => $path, 'line' => $h['line']];
                    }
                }
            }
        }
        return null;
    }

    /** @return list<array{method: string, subject: ?string, for: string, line: int}> subject: the class a plugin is for; for: `plugin`, `override` or `both` */
    private static function handled(string $code): array
    {
        try {
            $stmts = (new \PhpParser\ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
        } catch (\PhpParser\Error) {
            return [];
        }
        $stmts = (new \PhpParser\NodeTraverser(new \PhpParser\NodeVisitor\NameResolver()))->traverse($stmts);
        $finder = new \PhpParser\NodeFinder();
        $out = [];
        foreach ($finder->findInstanceOf($stmts, Node\Stmt\ClassMethod::class) as $m) {
            $subject = $m->params[0]->type ?? null;
            if ($m->isPublic() && $subject instanceof Node\Name && preg_match('~^(?:before|around|after)([A-Z]\w*)$~', $m->name->toString(), $x) === 1) {
                $out[] = ['method' => $x[1], 'subject' => $subject->toString(), 'for' => 'both', 'line' => $m->name->getStartLine()];
            }
        }
        foreach ($finder->findInstanceOf($stmts, Expr\CallLike::class) as $n) {
            $name = match (true) {
                $n instanceof Expr\New_ => $n->class instanceof Node\Name ? $n->class->getLast() : '',
                $n instanceof Expr\FuncCall => $n->name instanceof Node\Name ? $n->name->getLast() : '',
                $n instanceof Expr\MethodCall, $n instanceof Expr\NullsafeMethodCall, $n instanceof Expr\StaticCall => $n->name instanceof Node\Identifier ? $n->name->toString() : '',
                default => '',
            };
            $for = in_array(strtolower($name), self::PLUGINS, true) ? 'plugin' : (in_array(strtolower($name), self::METHOD, true) ? 'override' : null);
            if ($for === null || $n->isFirstClassCallable()) {
                continue;
            }
            foreach ($n->getArgs() as $arg) {
                if ($arg->value instanceof Node\Scalar\String_) {
                    $out[] = ['method' => $arg->value->value, 'subject' => null, 'for' => $for, 'line' => $n->getStartLine()];
                }
            }
        }
        return $out;
    }
}
