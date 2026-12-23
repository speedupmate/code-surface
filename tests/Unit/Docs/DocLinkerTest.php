<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Docs;

use CodeSurface\Diff\Differ;
use CodeSurface\Diff\DiffDocument;
use CodeSurface\Diff\DiffWriter;
use CodeSurface\Diff\Rules\RuleBook;
use CodeSurface\Docs\DocLinker;
use CodeSurface\Docs\DocsSources;
use CodeSurface\Support\Paths;
use CodeSurface\Tests\Support\SnapshotJson as S;
use PHPUnit\Framework\TestCase;

final class DocLinkerTest extends TestCase
{
    private const DOCS = __DIR__ . '/../../fixtures/docs';

    private function diff(bool $shared = false): DiffDocument
    {
        $m = S::method([S::param('a', 'int')]);
        $from = S::make('1.0.0', [
            ['php-api', 'class:Acme\\Demo\\Form', S::klass()],
            ['php-api', 'method:Acme\\Demo\\Form::init', $m],
            ['php-api', 'class:Acme\\Demo\\Model\\Form', S::klass()],
            ['php-api', 'method:Acme\\Demo\\Model\\Form::edit', $m],
            ['templates', 'template:frontend/Acme_Demo::form/view.phtml', ['calls' => [], 'child_html' => [], 'content_hash' => '0000000000000000', 'context_variables' => [], 'view_models' => [], 'wire' => []]],
        ], ['acme/runtime' => '^1.0']);
        $to = S::make('2.0.0', [
            ['php-api', 'class:Acme\\Demo\\Form', S::klass(['Acme\\Base'])],
            ['php-api', 'method:Acme\\Demo\\Form::init', S::method([S::param('a', 'int'), S::param('callback', '?callable', 'null')])],
            ['php-api', 'class:Acme\\Demo\\Model\\Form', S::klass()],
            ['php-api', 'method:Acme\\Demo\\Model\\Form::edit', S::method([S::param('id', 'int')])],
            ['templates', 'template:frontend/Acme_Demo::form/view.phtml', ['calls' => [], 'child_html' => [], 'content_hash' => '1111111111111111', 'context_variables' => [], 'view_models' => [], 'wire' => []]],
            ['layout', 'handle:frontend/acme_startup', ['page_layout' => null, 'updates' => []]],
        ], ['acme/runtime' => '~3.0']);
        $doc = (new Differ(RuleBook::default()))->diff($from, $to);
        $sources = new DocsSources(['packages' => ['acme/demo' => [['glob' => 'upgrading-to-*.md', 'scope' => 'file-version', 'shared' => $shared]]]], self::DOCS);
        (new DocLinker($sources))->enrich($doc);
        return $doc;
    }

    public function testLinksAndDocumentedOnly(): void
    {
        $doc = $this->diff();
        $links = [];
        foreach ($doc->items as $i) {
            foreach ($i->docs as $r) {
                $links[$i->key][] = $r->line;
            }
        }
        self::assertSame([13], $links['class:Acme\\Demo\\Form'], 'FQCN span');
        self::assertSame([13], $links['template:frontend/Acme_Demo::form/view.phtml'], 'template span');
        self::assertSame([15], $links['handle:frontend/acme_startup'], '<update handle> span');
        self::assertContains(17, $links['method:Acme\\Demo\\Form::init'], 'member span: only one "Form" class has init()');
        self::assertContains(20, $links['method:Acme\\Demo\\Model\\Form::edit'], 'member span inside the admonition list');
        self::assertArrayNotHasKey('method:Acme\\Demo\\Model\\Form::init', $links);
        self::assertSame(12, $doc->requires[0]->docs[0]->line, 'package span');

        $only = array_map(static fn ($o) => $o->line, $doc->documentedOnly);
        self::assertContains(16, $only, 'acme_<event> has no match');
        self::assertContains(27, $only, 'wire:model never links');
        self::assertNotContains(6, $only, 'intro paragraph is not documented-only');
        self::assertNotContains(23, $only, 'see-also paragraph is not documented-only');
        $wire = array_values(array_filter($doc->documentedOnly, static fn ($o) => $o->line === 27))[0];
        self::assertSame([], $wire->spans, 'directive spans are not identifiers');
        self::assertSame(['entries', 'linked', 'documented_only', 'doc_paths_unmatched'], array_keys($doc->docs['diagnostics']));
    }

    public function testSharedNotesAreFlaggedAndHiddenByDefault(): void
    {
        $plain = $this->diff();
        $doc = $this->diff(true);
        self::assertSame(count($plain->documentedOnly), count($doc->documentedOnly), 'shared entries are kept in diff.json');
        self::assertNotEmpty($doc->documentedOnly);
        foreach ($doc->documentedOnly as $o) {
            self::assertTrue($o->shared);
        }
        self::assertSame(count($doc->documentedOnly), $doc->docs['diagnostics']['documented_only_shared']);
        self::assertStringNotContainsString('"shared"', $plain->encode(), 'no shared field for unshared sources');

        $json = json_decode($doc->encode(), false);
        $md = (new \CodeSurface\Diff\DiffMarkdownRenderer())->render($json);
        self::assertStringContainsString(count($doc->documentedOnly) . ' more entries come from notes shared', $md);
        self::assertStringNotContainsString('upgrading-to-2.0.0.md#', substr($md, (int) strpos($md, '## Documented only')));
        $all = (new \CodeSurface\Diff\DiffMarkdownRenderer())->render($json, true);
        self::assertSame(count($doc->documentedOnly), substr_count($all, ' — shared note'));

        $read = \CodeSurface\Diff\DiffReader::fromJson($doc->encode());
        self::assertTrue($read->documentedOnly[0]->shared, 'reader keeps the flag');
    }

    public function testMissingNotesAreRecordedInTheHeader(): void
    {
        $doc = (new Differ(RuleBook::default()))->diff(S::make('1.0.0', []), S::make('2.0.0', [['layout', 'handle:frontend/acme_startup', ['page_layout' => null, 'updates' => []]]]));
        (new DocLinker(new DocsSources(['packages' => []], '/nonexistent')))->enrich($doc);
        self::assertSame(['commit' => null, 'index_version' => DocsSources::INDEX_VERSION, 'diagnostics' => ['notes_missing' => 1]], $doc->docs);
        (new \CodeSurface\Diff\DiffValidator(RuleBook::default()))->validate($doc);
        $json = $doc->encode();
        self::assertNull(json_decode($json, true)['docs']['commit']);
        self::assertNull(\CodeSurface\Diff\DiffReader::fromJson($json)->docs['commit']);
        $md = (new \CodeSurface\Diff\DiffMarkdownRenderer())->render(json_decode($json, false));
        self::assertStringContainsString('upgrade notes missing (`notes sync`)', $md);
    }

    public function testNoDocTextInOutputs(): void
    {
        $dir = sys_get_temp_dir() . '/code-surface-link-' . bin2hex(random_bytes(4));
        try {
            $paths = (new DiffWriter(RuleBook::default()))->write($dir, $this->diff());
            foreach ($paths as $p) {
                $out = (string) file_get_contents($p);
                foreach (['Intro paragraph', 'stays deferred', 'is rebuilt', 'need a change', 'for details'] as $sentence) {
                    self::assertStringNotContainsString($sentence, $out, "$sentence leaked into $p");
                }
            }
        } finally {
            Paths::removeDir($dir);
        }
    }
}
