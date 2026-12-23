<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Diff\Usage as U;
use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Extractor\JsEvents\JsScanner;
use CodeSurface\Extractor\JsEvents\Patterns;
use CodeSurface\Extractor\Templates\TemplatesExtractor;
use CodeSurface\Parse\Template\TemplateSegmenter;
use CodeSurface\Parse\Template\TemplateView;
use CodeSurface\Parse\Xml\XmlService;

/**
 * Raw template and JS usages: browser events, global API paths, template ids, and the templates a theme overrides.
 */
final class TemplateUsages
{
    /** @return list<RawUsage> */
    public function extract(ExtractionContext $ctx): array
    {
        $tree = $ctx->tree;
        $seg = $ctx->service(TemplateSegmenter::class);
        $scanner = new JsScanner();
        $out = [];
        foreach ($tree->files as $file) {
            $isTemplate = str_ends_with($file, '.phtml');
            if (!$isTemplate && !preg_match('~/web/.+\.js$~', $file)) {
                continue;
            }
            $module = $isTemplate ? $tree->metadata->moduleFor($file) : null;
            // in a theme folder a module's template replaces the one of the parent theme or the module
            if (isset($module['view_prefix']) && preg_match('~^view/([a-z_]+)/templates/(.+)$~', (string) $tree->metadata->pathInModule($file), $o) === 1) {
                $out[] = new RawUsage('template-override', "{$module['name']}::{$o[2]}", U::Render, $file, 1, ['area' => $o[1], 'hash' => TemplatesExtractor::contentHash($tree->read($file))]);
            }
            $view = $isTemplate ? $seg->view($file) : new TemplateView($file, $tree->read($file));
            foreach (\CodeSurface\Support\RegexError::inFile($file, static fn (): array => $scanner->scan($view->html)) as $f) {
                $line = $view->lineAt($f['offset']);
                if ($f['type'] === 'api') {
                    $out[] = new RawUsage('js-api', $f['name'], U::Call, $file, $line);
                    continue;
                }
                if ($f['type'] === 'dynamic') {
                    continue;
                }
                $name = JsScanner::eventName($f['name'], $f['q']);
                if ($name === null || Patterns::isNative($name)) {
                    continue;
                }
                $out[] = $f['type'] === 'listen'
                    ? new RawUsage('browser-listen', $name, U::Listen, $file, $line)
                    : new RawUsage('browser-dispatch', $name, U::Call, $file, $line);
            }
            if ($isTemplate && \CodeSurface\Support\Regex::matchAll('~[\'"]([A-Z][A-Za-z0-9]+_[A-Za-z0-9]+::[\w/.-]+\.phtml)[\'"]~', $tree->read($file), $m, PREG_OFFSET_CAPTURE) > 0) {
                $raw = $tree->read($file);
                foreach ($m[1] as [$id, $off]) {
                    $out[] = new RawUsage('template-id', $id, U::Render, $file, substr_count($raw, "\n", 0, $off) + 1);
                }
            }
        }
        return $out;
    }
}
