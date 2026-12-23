<?php

declare(strict_types=1);

namespace CodeSurface\Docs;

/** A classified identifier span. */
final class Span
{
    public const FORMS = ['fqcn', 'member', 'short-class', 'snake', 'template', 'js-api', 'js-event', 'config', 'package'];

    public function __construct(
        public readonly string $form,
        public readonly string $value,
        public readonly string $raw,
        public readonly ?string $member = null,
    ) {
    }
}
