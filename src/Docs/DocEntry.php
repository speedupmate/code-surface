<?php

declare(strict_types=1);

namespace CodeSurface\Docs;

/**
 * A bullet or paragraph of a doc file. The text stays in memory: it is used only to find spans and
 * "see also" paragraphs and is never written anywhere.
 */
final class DocEntry
{
    /**
     * @param list<string> $heading heading path including admonition titles
     * @param list<string> $spans raw identifier candidate spans (inline code and bold)
     */
    public function __construct(
        public readonly string $file,
        public readonly array $heading,
        public readonly string $anchor,
        public readonly int $line,
        public readonly string $type,
        public readonly array $spans,
        private readonly string $text,
    ) {
    }

    public function textSha(): string
    {
        return substr(hash('sha256', $this->text), 0, 16);
    }

    /** A paragraph (never a bullet) that only points elsewhere: a Markdown link and no identifier spans. */
    public function isSeeAlso(): bool
    {
        return $this->type === 'paragraph' && $this->spans === [] && preg_match('~\]\([^)]+\)~', $this->text) === 1;
    }

    /** Whether the entry's text contains a word (case-sensitive, whole word). Text itself never leaves. */
    public function mentionsWord(string $word): bool
    {
        return preg_match('~(?<![\w\\\\])' . preg_quote($word, '~') . '(?![\w\\\\])~', $this->text) === 1;
    }

    /** The section path below the document title, e.g. ["Upgrading From 1.x", "Customizations That Need a Change"]. */
    public function sectionPath(): array
    {
        return array_slice($this->heading, 1);
    }
}
