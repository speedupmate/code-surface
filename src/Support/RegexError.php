<?php

declare(strict_types=1);

namespace CodeSurface\Support;

final class RegexError extends \RuntimeException
{
    /**
     * @template T
     * @param \Closure(): T $read
     * @return T
     */
    public static function inFile(string $path, \Closure $read): mixed
    {
        try {
            return $read();
        } catch (RegexError $e) {
            throw new self("$path: {$e->getMessage()}", 0, $e);
        }
    }
}
