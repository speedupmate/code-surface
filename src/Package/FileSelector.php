<?php

declare(strict_types=1);

namespace CodeSurface\Package;

/**
 * Glob excludes matched against tree-relative paths: "**" spans directories, "*" and "?" do not.
 */
final class FileSelector
{
    /** @var list<string> */
    private array $regexes;

    /** @param list<string> $excludes */
    public function __construct(private readonly array $excludes)
    {
        $this->regexes = array_map(self::toRegex(...), $excludes);
    }

    /** @return list<string> sorted */
    public function excludes(): array
    {
        $e = array_values(array_unique($this->excludes));
        sort($e, SORT_STRING);
        return $e;
    }

    public function isExcluded(string $path): bool
    {
        foreach ($this->regexes as $r) {
            if (preg_match($r, $path) === 1) {
                return true;
            }
        }
        return false;
    }

    public static function toRegex(string $glob): string
    {
        $out = '';
        $n = strlen($glob);
        for ($i = 0; $i < $n; $i++) {
            $c = $glob[$i];
            if ($c === '*' && ($glob[$i + 1] ?? '') === '*') {
                $i++;
                if (($glob[$i + 1] ?? '') === '/') {
                    $i++;
                    $out .= '(?:.*/)?';
                } else {
                    $out .= '.*';
                }
            } elseif ($c === '*') {
                $out .= '[^/]*';
            } elseif ($c === '?') {
                $out .= '[^/]';
            } else {
                $out .= preg_quote($c, '~');
            }
        }
        return '~^' . $out . '$~';
    }
}
