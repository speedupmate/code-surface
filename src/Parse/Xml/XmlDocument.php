<?php

declare(strict_types=1);

namespace CodeSurface\Parse\Xml;

final class XmlDocument
{
    /** @param list<string> $errors libxml messages (never written to snapshots) */
    public function __construct(public readonly string $path, public readonly ?\DOMDocument $dom, public readonly array $errors)
    {
    }

    public function ok(): bool
    {
        return $this->dom !== null;
    }
}
