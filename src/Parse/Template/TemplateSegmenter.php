<?php

declare(strict_types=1);

namespace CodeSurface\Parse\Template;

use CodeSurface\Extractor\ExtractionContext;

final class TemplateSegmenter
{
    /** @var array<string, TemplateView> */
    private array $cache = [];

    public function __construct(private readonly ExtractionContext $context)
    {
    }

    public function view(string $path): TemplateView
    {
        return $this->cache[$path] ??= self::fromCode($path, $this->context->tree->read($path));
    }

    public static function fromCode(string $path, string $code): TemplateView
    {
        $html = '';
        $php = null;
        foreach (\PhpToken::tokenize($code) as $t) {
            if ($php === null) {
                if ($t->id === T_INLINE_HTML) {
                    $html .= $t->text;
                } elseif ($t->id === T_OPEN_TAG || $t->id === T_OPEN_TAG_WITH_ECHO) {
                    $php = $t->text;
                } else {
                    $php = $t->text;
                }
                continue;
            }
            $php .= $t->text;
            if ($t->id === T_CLOSE_TAG) {
                $html .= TemplateView::PLACEHOLDER . str_repeat("\n", substr_count($php, "\n"));
                $php = null;
            }
        }
        if ($php !== null) {
            $html .= TemplateView::PLACEHOLDER . str_repeat("\n", substr_count($php, "\n"));
        }
        return new TemplateView($path, $html);
    }
}
