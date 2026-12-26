<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\JsEvents;

use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Extractor\Extractor;
use CodeSurface\Extractor\Support\ItemCollector;
use CodeSurface\Support\RegexError;
use CodeSurface\Pack\Pack;
use CodeSurface\Pack\Packs;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Package\PackageTree;
use CodeSurface\Parse\Php\Deprecation;
use CodeSurface\Parse\Template\TemplateSegmenter;
use CodeSurface\Parse\Template\TemplateView;
use CodeSurface\Parse\Xml\XmlService;
use CodeSurface\Snapshot\ExtractorRef;
use CodeSurface\Snapshot\Key;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\SourceLocation;

/**
 * Custom browser events dispatched and listened to, and global JS API paths.
 */
final class JsEventsExtractor implements Extractor
{
    /** 4: `deprecated` of API paths */
    public const VERSION = 4;

    public function __construct(private readonly PackageConfig $config = new PackageConfig(['default_excludes' => [], 'packages' => []]))
    {
    }

    public function id(): string
    {
        return 'js-events';
    }

    public function kind(): Kind
    {
        return Kind::jsEvents();
    }

    public function version(): int
    {
        return self::VERSION;
    }

    public function dependsOn(): array
    {
        return array_map('strval', array_keys(self::packEvents()));
    }

    /** @return array<string, \Closure> kind => its browser events (Pack::browserEvents()) */
    private static function packEvents(): array
    {
        return Packs::merge(static fn (Pack $p): array => $p->browserEvents());
    }

    public function extract(PackageTree $tree, ExtractionContext $context): iterable
    {
        $xml = $context->service(XmlService::class);
        $segmenter = $context->service(TemplateSegmenter::class);
        $scanner = new JsScanner();
        /** @var array<string, array{sets: array<string, array<string, true>>, sources: list<SourceLocation>}> $acc */
        $acc = [];

        $files = [];
        foreach ($xml->moduleFiles('~^view/[a-z_]+/templates/.+\.phtml$~') as $f) {
            $files[$f] = $segmenter->view($f);
        }
        foreach ($xml->moduleFiles('~^view/[a-z_]+/web/.+\.js$~') as $f) {
            $files[$f] = new TemplateView($f, $tree->read($f));
        }
        ksort($files, SORT_STRING);

        // Follow alias assignments from each API root to object literals that define it (e.g.
        // window.A = window.B; window.B = C; var C = {...}).
        $edges = [];
        foreach ($files as $file => $view) {
            foreach (RegexError::inFile($file, static fn (): array => JsScanner::aliasEdges($view->html)) as [$from, $to]) {
                $edges[$from][$to] = true;
            }
        }
        $aliases = [];
        $roots = Patterns::apiRoots();
        foreach ($roots as $root) {
            $queue = [$root];
            $seen = [$root => true];
            while ($queue !== []) {
                $n = array_shift($queue);
                foreach (array_keys($edges[$n] ?? []) as $to) {
                    if (!isset($seen[$to]) && !in_array($to, $roots, true)) {
                        $seen[$to] = true;
                        $aliases[$to] = $root;
                        $queue[] = $to;
                    }
                }
            }
        }
        ksort($aliases, SORT_STRING);
        /** @var array<string, string> $deprecated API path => what its @deprecated comment says */
        $deprecated = [];
        $read = [];
        // the file itself: a template's comments are PHP, which the view leaves out
        $lines = static function (string $file) use (&$read, $tree): array {
            return $read[$file] ??= preg_split('~\R~', $tree->read($file)) ?: [];
        };
        foreach ($files as $file => $view) {
            foreach ($aliases as $alias => $root) {
                foreach ($scanner->objectDefinitions($view->html, $alias, $root) as $f) {
                    $this->deprecate($deprecated, $f['name'], $lines($file), $view->lineAt($f['offset']));
                    $this->add($acc, 'api:' . $f['name'], ['roles' => 'defined'], new SourceLocation($file, $view->lineAt($f['offset'])));
                }
            }
        }
        foreach ($this->config->apiBundles($tree->metadata->name) as $root => $bundles) {
            $found = array_filter($tree->files, static fn (string $f): bool => (new \CodeSurface\Package\FileSelector($bundles))->isExcluded($f));
            if ($found === []) {
                $context->diagnostics->increment("api_root_unscanned:$root");
            }
        }

        foreach ($files as $file => $view) {
            foreach (RegexError::inFile($file, static fn (): array => $scanner->scan($view->html)) as $f) {
                $loc = new SourceLocation($file, $view->lineAt($f['offset']));
                if ($f['type'] === 'dynamic') {
                    $context->diagnostics->increment('dynamic_name');
                    continue;
                }
                if ($f['type'] === 'api') {
                    $this->add($acc, 'api:' . $f['name'], ['roles' => $f['role']], $loc);
                    if ($f['role'] === 'defined') {
                        $this->deprecate($deprecated, $f['name'], $lines($file), $loc->line);
                    }
                    continue;
                }
                $name = JsScanner::eventName($f['name'], $f['q']);
                if ($name === null) {
                    $context->diagnostics->increment('dynamic_name');
                    continue;
                }
                if (Patterns::isNative($name)) {
                    continue;
                }
                $this->add($acc, $f['type'] . ':' . Key::name($name), ['mechanisms' => $f['mechanism'], 'targets' => $f['target']], $loc);
            }
        }

        foreach (self::packEvents() as $kind => $events) {
            foreach ($events([...$context->items($kind)]) as [$event, $mechanism, $sources]) {
                $this->add($acc, 'dispatch:' . $event, ['mechanisms' => $mechanism, 'targets' => 'window'], ...$sources);
            }
        }

        $items = new ItemCollector(Kind::jsEvents(), new ExtractorRef($this->id(), $this->version()));
        foreach ($acc as $key => $data) {
            $attrs = [];
            foreach ($data['sets'] as $name => $set) {
                $values = array_map('strval', array_keys($set));
                sort($values, SORT_STRING);
                $attrs[$name] = $values;
            }
            if (str_starts_with($key, 'api:')) {
                // a member of a deprecated object is deprecated with it
                for ($path = substr($key, 4), $attrs['deprecated'] = null; $attrs['deprecated'] === null && $path !== ''; $path = implode('.', array_slice(explode('.', $path), 0, -1))) {
                    $attrs['deprecated'] = $deprecated[$path] ?? null;
                }
            }
            $items->set($key, $attrs, ...$data['sources']);
        }
        return $items->items();
    }

    /** @param array<string, string> $deprecated @param list<string> $lines */
    private function deprecate(array &$deprecated, string $path, array $lines, int $line): void
    {
        $text = isset($deprecated[$path]) ? null : Deprecation::above($lines, $line);
        if ($text !== null) {
            $deprecated[$path] = $text;
        }
    }

    /**
     * @param array<string, array{sets: array<string, array<string, true>>, sources: list<SourceLocation>}> $acc
     * @param array<string, string> $values attribute => value added to the set
     */
    private function add(array &$acc, string $key, array $values, SourceLocation ...$sources): void
    {
        $acc[$key] ??= ['sets' => [], 'sources' => []];
        foreach ($values as $attr => $v) {
            $acc[$key]['sets'][$attr][$v] = true;
        }
        array_push($acc[$key]['sources'], ...$sources);
    }
}
