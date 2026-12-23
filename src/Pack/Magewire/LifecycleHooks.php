<?php

declare(strict_types=1);

namespace CodeSurface\Pack\Magewire;

/**
 * Lifecycle hook names and non-callable attributes per Magewire major. Changing either list
 * changes output and bumps the extractor version.
 */
final class LifecycleHooks
{
    private const EXACT = ['boot', 'booted', 'mount', 'hydrate', 'dehydrate', 'render', 'rendering', 'rendered', 'exception', 'updating', 'updated'];
    private const PREFIXES = ['updating', 'updated', 'hydrate', 'dehydrate'];

    /**
     * PHP attributes (last name segment) that make a public method non-callable from the browser.
     * Magewire 3.7.2 ships only Lazy, Locked and On (vendor/magewirephp/magewire/dist/Attributes);
     * none of them blocks a method, and its own rule is "public, non-static, not __*, not framework".
     */
    public const NON_CALLABLE_ATTRIBUTES = [1 => [], 3 => []];

    public static function isHook(string $method, ?int $major): bool
    {
        $m = strtolower($method);
        if (in_array($m, self::EXACT, true)) {
            return true;
        }
        foreach (self::PREFIXES as $p) {
            if (str_starts_with($m, $p) && strlen($m) > strlen($p) && ctype_upper($method[strlen($p)])) {
                return true;
            }
        }
        return false;
    }
}
