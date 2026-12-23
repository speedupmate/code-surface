<?php

declare(strict_types=1);

namespace CodeSurface\Parse\Php;

use CodeSurface\Extractor\ExtractionContext;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * Parses each file once per build, with names resolved (originals preserved) and parent links.
 * A parse error is returned, never thrown; callers count it in their diagnostics.
 */
final class PhpParseService
{
    private Parser $parser;
    /** @var array<string, ParsedFile> */
    private array $cache = [];

    public function __construct(private readonly ExtractionContext $context)
    {
        $this->parser = (new ParserFactory())->createForNewestSupportedVersion();
    }

    public function parse(string $path): ParsedFile
    {
        return $this->cache[$path] ??= $this->parseCode($path, $this->context->tree->read($path));
    }

    public function parseCode(string $path, string $code): ParsedFile
    {
        try {
            $stmts = $this->parser->parse($code) ?? [];
        } catch (\PhpParser\Error $e) {
            return new ParsedFile($path, null, $e->getRawMessage());
        }
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver(null, ['preserveOriginalNames' => true, 'replaceNodes' => true]));
        $traverser->addVisitor(new ParentConnectingVisitor());
        /** @var list<\PhpParser\Node\Stmt> $stmts */
        $stmts = $traverser->traverse($stmts);
        return new ParsedFile($path, $stmts);
    }

    /** @return list<string> selected PHP files (not templates), byte order */
    public function phpFiles(): array
    {
        return $this->context->tree->filesMatching('~\.php$~');
    }
}
