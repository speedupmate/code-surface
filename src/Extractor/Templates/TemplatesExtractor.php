<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\Templates;

use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Extractor\Extractor;
use CodeSurface\Extractor\Support\ItemCollector;
use CodeSurface\Package\PackageTree;
use CodeSurface\Parse\Php\CallArgs;
use CodeSurface\Parse\Php\PhpParseService;
use CodeSurface\Parse\Template\TemplateSegmenter;
use CodeSurface\Parse\Template\TemplateView;
use CodeSurface\Parse\Xml\XmlService;
use CodeSurface\Snapshot\ExtractorRef;
use CodeSurface\Snapshot\Key;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\SourceLocation;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

/**
 * Template paths and what each template relies on from its rendering context.
 * Template markup and text are never recorded, only identifiers.
 */
final class TemplatesExtractor implements Extractor
{
    /** 2: content_hash leaves out PHP comments and the amount of whitespace */
    public const VERSION = 2;
    private const SUPERGLOBALS = ['GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE', '_SESSION', '_REQUEST', '_ENV'];
    private const CHILD_METHODS = ['getchildhtml', 'getchildblock', 'getblockhtml'];

    public function id(): string
    {
        return 'templates';
    }

    public function kind(): Kind
    {
        return Kind::templates();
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
        $php = $context->service(PhpParseService::class);
        $segmenter = $context->service(TemplateSegmenter::class);
        $items = new ItemCollector(Kind::templates(), new ExtractorRef($this->id(), $this->version()));
        foreach ($xml->moduleFiles('~^view/[a-z_]+/templates/.+\.phtml$~') as $file) {
            $area = $xml->area($file);
            $module = $tree->metadata->moduleFor($file)['name'] ?? null;
            if ($area === null || $module === null) {
                $context->diagnostics->increment('unknown_area');
                continue;
            }
            $inModule = (string) $tree->metadata->pathInModule($file);
            $path = substr($inModule, strlen("view/$area/templates/"));
            $attrs = ['context_variables' => [], 'calls' => [], 'view_models' => [], 'child_html' => [], 'wire' => [], 'content_hash' => ''];
            $parsed = $php->parse($file);
            if ($parsed->ok()) {
                $attrs = array_merge($attrs, $this->analyse($parsed->stmts, $context));
            } else {
                $context->diagnostics->increment('parse_error');
            }
            $attrs['wire'] = self::wire($segmenter->view($file));
            $attrs['content_hash'] = self::contentHash($tree->read($file));
            $items->set("template:$area/$module::" . Key::name($path), $attrs, new SourceLocation($file, 1));
        }
        return $items->items();
    }

    /** Of what a template does: a new copyright line, comment or indentation keeps it. HTML comments count (Knockout uses them). */
    public static function contentHash(string $content): string
    {
        $code = '';
        foreach (\PhpToken::tokenize($content) as $t) {
            $code .= $t->is([T_COMMENT, T_DOC_COMMENT]) ? ' ' : $t->text;
        }
        return substr(hash('sha256', trim(\CodeSurface\Support\Regex::replace('~\s+~', ' ', $code))), 0, 16);
    }

    /**
     * @param list<Node\Stmt> $stmts
     * @return array{context_variables: list<string>, calls: list<string>, view_models: list<string>, child_html: list<string>}
     */
    private function analyse(array $stmts, ExtractionContext $context): array
    {
        $scan = new class () extends NodeVisitorAbstract {
            /** @var \SplObjectStorage<Node, true> */
            public \SplObjectStorage $writes;
            /** @var array<string, true> */
            public array $assigned = [];
            /** @var array<string, true> */
            public array $contextVars = [];
            /** @var array<string, string> variable => view model FQCN */
            public array $vmVars = [];

            public function __construct()
            {
                $this->writes = new \SplObjectStorage();
            }

            public function enterNode(Node $node)
            {
                if ($node instanceof Expr\Assign || $node instanceof Expr\AssignRef || $node instanceof Expr\AssignOp) {
                    $this->markWrites($node->var);
                    if ($node instanceof Expr\Assign && $node->var instanceof Expr\Variable && is_string($node->var->name)) {
                        $fqcn = TemplatesExtractorHelper::viewModelOf($node->expr);
                        if ($fqcn !== null) {
                            $this->vmVars[$node->var->name] = $fqcn;
                        }
                    }
                } elseif ($node instanceof Node\Stmt\Foreach_) {
                    $this->markWrites($node->valueVar);
                    if ($node->keyVar !== null) {
                        $this->markWrites($node->keyVar);
                    }
                } elseif ($node instanceof Node\Param || $node instanceof Node\StaticVar) {
                    $this->markWrites($node->var);
                } elseif ($node instanceof Node\Stmt\Catch_ && $node->var !== null) {
                    $this->markWrites($node->var);
                } elseif ($node instanceof Node\Stmt\Global_) {
                    foreach ($node->vars as $v) {
                        $this->markWrites($v);
                    }
                } elseif ($node instanceof Expr\Variable && is_string($node->name)) {
                    if ($this->writes->offsetExists($node)) {
                        $this->assigned[$node->name] = true;
                    } elseif (!isset($this->assigned[$node->name])) {
                        $this->contextVars[$node->name] = true;
                    }
                }
                return null;
            }

            private function markWrites(Node $target): void
            {
                if ($target instanceof Expr\Variable) {
                    $this->writes->offsetSet($target, true);
                    return;
                }
                if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
                    foreach ($target->items as $item) {
                        if ($item !== null) {
                            $this->markWrites($item->value);
                        }
                    }
                }
            }
        };
        $traverser = new NodeTraverser($scan);
        $traverser->traverse($stmts);
        $contextVars = array_diff(array_keys($scan->contextVars), self::SUPERGLOBALS);

        $calls = [];
        $viewModels = [];
        $children = [];
        $finder = new \PhpParser\NodeFinder();
        foreach ($finder->find($stmts, static fn (Node $n): bool => $n instanceof Expr\MethodCall || $n instanceof Expr\NullsafeMethodCall) as $call) {
            $vm = TemplatesExtractorHelper::viewModelOf($call);
            if ($vm !== null) {
                $viewModels[$vm] = true;
            }
            $receiver = null;
            if ($call->var instanceof Expr\Variable && is_string($call->var->name)) {
                $name = $call->var->name;
                if (isset($scan->vmVars[$name])) {
                    $receiver = 'vm:' . $scan->vmVars[$name];
                } elseif (in_array($name, $contextVars, true)) {
                    $receiver = '$' . $name;
                }
            } elseif (($chained = TemplatesExtractorHelper::viewModelOf($call->var)) !== null) {
                $receiver = 'vm:' . $chained;
            }
            if ($receiver === null) {
                continue;
            }
            if (!$call->name instanceof Node\Identifier) {
                $context->diagnostics->increment('dynamic_call');
                continue;
            }
            $method = $call->name->toString();
            $calls[$receiver . '->' . $method] = true;
            if ($receiver === '$block' && in_array(strtolower($method), self::CHILD_METHODS, true)) {
                $arg = CallArgs::of($call)[0]->value ?? null;
                if ($arg instanceof Node\Scalar\String_) {
                    $children[$arg->value] = true;
                }
            }
        }
        return [
            'context_variables' => self::set(array_values($contextVars)),
            'calls' => self::set(array_keys($calls)),
            'view_models' => self::set(array_keys($viewModels)),
            'child_html' => self::set(array_keys($children)),
        ];
    }

    /** @param list<int|string> $values @return list<string> */
    private static function set(array $values): array
    {
        $values = array_values(array_unique(array_map('strval', $values)));
        sort($values, SORT_STRING);
        return $values;
    }

    /** @return list<string> */
    private static function wire(TemplateView $view): array
    {
        $out = [];
        if (\CodeSurface\Support\Regex::matchAll('~(?<=[\s"\'])wire:([A-Za-z][\w-]*)((?:\.[\w-]+)*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'))?~', $view->html, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $match) {
                $directive = $match[1];
                if (!str_contains($match[0], '=')) {
                    $out[$directive] = true;
                    continue;
                }
                $value = ($match[4] ?? '') !== '' ? $match[4] : ($match[3] ?? '');
                $target = '*';
                if (preg_match('~^\s*\$?([A-Za-z_][\w]*(?:\.[A-Za-z_][\w]*)*)~', $value, $t) === 1
                    && !str_contains($t[1], TemplateView::PLACEHOLDER)) {
                    $target = $t[1];
                }
                $out[$directive . '=' . $target] = true;
            }
        }
        return self::set(array_keys($out));
    }
}
