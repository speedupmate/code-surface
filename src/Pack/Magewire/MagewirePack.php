<?php

declare(strict_types=1);

namespace CodeSurface\Pack\Magewire;

use CodeSurface\Check\NewVersion;
use CodeSurface\Check\RawUsage;
use CodeSurface\Diff\DiffDocument;
use CodeSurface\Diff\Usage;
use CodeSurface\Pack\CheckedExtension;
use CodeSurface\Pack\Pack;
use CodeSurface\Pack\PhpClass;
use CodeSurface\Parse\Php\CallArgs;
use CodeSurface\Parse\Php\ClassIndex;
use CodeSurface\Snapshot\KeyGrammar;
use CodeSurface\Version\Constraints;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;

/** Magewire: components of any package that uses it, and the framework package itself. */
final class MagewirePack extends Pack
{
    public const MAGEWIRE = 'magewirephp/magewire';
    /** Methods of a component that send an event => position of its name */
    private const EMITS = ['emit' => 0, 'emitUp' => 0, 'emitSelf' => 0, 'emitTo' => 1, 'dispatch' => 0, 'dispatchBrowserEvent' => 0];

    public function id(): string
    {
        return 'magewire';
    }

    public function label(): string
    {
        return 'Magewire';
    }

    public function packages(): array
    {
        return [
            self::MAGEWIRE => [
                'sharing' => 'public',                                                 // MIT
                'sources_branch' => 'magewire',
                'public_url' => 'https://github.com/magewirephp/magewire',
                'extra_excludes' => [
                    '**/Playwright/**',
                    '**/layout/magewire_playwright_*.xml',
                    '**/templates/tests/magewire/playwright/**',
                    'portman/**',
                    '**/*.min.js',
                    '**/*.esm.js',
                    '**/*.csp.js',
                    '**/*.csp.*.js',
                    '**/*.js.map',
                ],
                'api_bundles' => ['Magewire' => ['**/web/js/magewire.js', '**/web/js/livewire.js']],
                // Lifecycle hooks the framework calls by name when a component defines them (Magewire 3:
                // SupportLifecycleHooks::callHook; Magewire 1: the same names). Magewire 1 documents them as @method on
                // Component, Magewire 3 does not; dropping that documentation is informational (CallerAwareRating).
                'lifecycle_hooks' => [
                    'Magewirephp\\Magewire\\Component' => ['boot', 'booted', 'mount', 'hydrate', 'dehydrate', 'updating', 'updated', 'rendering', 'rendered', 'exception', 'placeholder', 'initialize'],
                ],
            ],
        ];
    }

    public function vendors(): array
    {
        return ['magewirephp/'];
    }

    public function followed(): array
    {
        return [self::MAGEWIRE => 'Magewire'];
    }

    public function diffPairs(): array
    {
        return [self::MAGEWIRE => [['1.13.4', '3.7.2'], ['1.13.4', '3.8.1'], ['3.7.2', '3.8.0'], ['3.8.0', '3.8.1']]];
    }

    public function noteHeadings(): array
    {
        return [self::MAGEWIRE => 'Magewire'];
    }

    public function kinds(): array
    {
        return ['magewire' => ['call', 'listen', 'override', 'render']];
    }

    public function classKinds(): array
    {
        return ['magewire' => 'component'];
    }

    /** `window.Magewire`, since js-events version 2 (generation b2) */
    public function apiRoots(): array
    {
        return ['Magewire'];
    }

    public function libraryEvents(): array
    {
        return ['livewire:'];
    }

    public function componentArguments(): array
    {
        return ['magewire'];
    }

    /** Component events sent to the browser: dispatchBrowserEvent() of Magewire 1, dispatch() of Magewire 3. */
    public function browserEvents(): array
    {
        return ['magewire' => static function (array $items): iterable {
            $majors = [];
            foreach ($items as $item) {
                if (str_starts_with($item->key, 'component:')) {
                    $majors[substr($item->key, strlen('component:'))] = $item->attributes['magewire_major'];
                }
            }
            foreach ($items as $item) {
                if (preg_match('~^out:(.+)@(dispatchBrowserEvent|dispatch):(.+)$~', $item->key, $m) !== 1) {
                    continue;
                }
                if ($m[2] === 'dispatch' && ($majors[$m[1]] ?? null) !== 3) {
                    continue;
                }
                yield [$m[3], 'magewire', $item->sources];
            }
        }];
    }

    public function hows(): array
    {
        return ['magewire-emit' => ['channel' => 'magewire', 'sends' => true], 'magewire-listener' => ['channel' => 'magewire', 'sends' => false]];
    }

    /** Events a component listens to: its `$listeners` property. */
    public function phpUsages(PhpClass $class): void
    {
        foreach ($class->node->stmts as $s) {
            foreach ($s instanceof Stmt\Property ? $s->props : [] as $p) {
                if ($p->name->toString() !== 'listeners' || !$p->default instanceof Expr\Array_) {
                    continue;
                }
                foreach ($p->default->items as $item) {
                    $ev = $item->key instanceof String_ ? $item->key->value : ($item->value instanceof String_ ? $item->value->value : null);
                    if ($ev !== null) {
                        $class->add('magewire-listener', "{$class->external}::$ev", Usage::Listen, $item, ['event' => $ev]);
                    }
                }
            }
        }
    }

    /** Events a component sends. */
    public function ownCall(PhpClass $class, string $method, Expr\MethodCall|Expr\NullsafeMethodCall $call): void
    {
        $arg = isset(self::EMITS[$method]) ? CallArgs::of($call)[self::EMITS[$method]]->value ?? null : null;
        $ev = $arg === null ? null : $class->eventName($arg);
        if ($ev !== null) {
            $class->add('magewire-emit', "{$class->external}::$ev", Usage::Call, $call, ['event' => $ev, 'via' => $method]);
        }
    }

    /** A listener stands for the components that send the event, an emit for those that listen to it. */
    public function targets(RawUsage $usage, array $items): array
    {
        if ($usage->how !== 'magewire-listener' && $usage->how !== 'magewire-emit') {
            return [];
        }
        $ev = (string) ($usage->extra['event'] ?? '');
        $out = [];
        foreach (array_keys($items) as $id) {
            $hit = $usage->how === 'magewire-listener'
                ? str_starts_with($id, 'magewire|out:') && str_ends_with($id, ':' . $ev)
                : str_starts_with($id, 'magewire|listener:') && str_ends_with($id, '@' . $ev);
            if ($hit) {
                $out[] = ['magewire', substr($id, 9)];
            }
        }
        if ($usage->how === 'magewire-emit' && ($usage->extra['via'] ?? '') === 'dispatchBrowserEvent') {
            $out[] = ['js-events', 'listen:' . $ev];
        }
        return $out;
    }

    /**
     * Magewire 3 sends with dispatch() what Magewire 1 sent with emit() or dispatchBrowserEvent(): the event is the same. That a
     * component runs on a new major says nothing about one usage; what it lost is listed member by member.
     */
    public function usageRating(array $item, \CodeSurface\Check\Usage $usage, NewVersion $new): ?array
    {
        if ($item['kind'] !== 'magewire') {
            return null;
        }
        if ($item['rules'] === ['magewire.component.major-changed']) {
            return ['additive', 'the component runs on another major version of Magewire; its changed members are listed by themselves'];
        }
        if ($item['change'] !== 'removed' || preg_match('~^out:(.+)@\w+:(.+)$~', (string) $item['key'], $m) !== 1) {
            return null;
        }
        $senders = $new->packKeys('magewire', '~^out:.+@(emit|emitUp|emitSelf|emitTo|dispatch):' . preg_quote($m[2], '~') . '$~');
        foreach ($senders as $key) {
            if (str_starts_with($key, "out:{$m[1]}@")) {
                return ['additive', 'the event is still sent, now with ' . substr($key, strlen("out:{$m[1]}@"), -strlen($m[2]) - 1) . '()'];
            }
        }
        return $senders === [] ? null : ['possibly-breaking', "{$m[1]} no longer sends the event; still sent by " . explode('@', substr($senders[0], 4))[0]];
    }

    public function extractors(): array
    {
        return [new MagewireExtractor()];
    }

    public function keyGrammar(): array
    {
        $F = KeyGrammar::FQCN;
        $I = KeyGrammar::IDENT;
        $T = KeyGrammar::TAIL;
        return ['magewire' => [
            'component' => ["component:$F", ['magewire_major', 'abstract', 'extends', 'php_attributes', 'uncallables', 'loader', 'lifecycle_hooks', 'layout_bindings']],
            'property' => ["property:$F::\\$$I", ['type', 'default', 'php_attributes', 'declared_in']],
            'method' => ["method:$F::$I", ['params', 'return_type', 'php_attributes', 'declared_in']],
            'listener' => ["listener:$F@$T", ['handler', 'via']],
            'out' => ["out:$F@(?:emit|emitUp|emitSelf|emitTo|dispatch|dispatchBrowserEvent):$T", []],
        ]];
    }

    public function rules(): array
    {
        return ['magewire' => new MagewireRules()];
    }

    public function crossesMajor(DiffDocument $doc): bool
    {
        return self::from1To3($doc->package, $doc->from['version'], $doc->to['version'], $doc->requiresContext['from'], $doc->requiresContext['to']);
    }

    /** Arguments and return values of hooks, and the array form of the layout argument: in the report of Magewire itself, or of the package that brings it when only that one is checked. */
    public function extensionFindings(CheckedExtension $extension): array
    {
        if (($extension->package !== self::MAGEWIRE && in_array(self::MAGEWIRE, $extension->packages, true))
            || !self::from1To3($extension->package, $extension->from, $extension->to, $extension->requiresFrom, $extension->requiresTo)) {
            return [];
        }
        $hooks = new Hooks($extension, $extension->code->service(ClassIndex::class));
        return [...(new HookReturns($hooks))->find(), ...(new HookArguments($hooks))->find(), ...ArrayArgument::find($extension->code)];
    }

    /**
     * From Magewire 1 to 3: of Magewire itself, or of the version a package requires.
     *
     * @param array<string, string> $requiresFrom
     * @param array<string, string> $requiresTo
     */
    private static function from1To3(string $package, string $from, string $to, array $requiresFrom, array $requiresTo): bool
    {
        if ($package === self::MAGEWIRE) {
            return (int) explode('.', $from)[0] < 3 && (int) explode('.', $to)[0] >= 3;
        }
        $b = $requiresFrom[self::MAGEWIRE] ?? null;
        $a = $requiresTo[self::MAGEWIRE] ?? null;
        return $b !== null && $a !== null && Constraints::lowestMajor($b) === 1 && Constraints::lowestMajor($a) === 3;
    }
}
