<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\JsEvents;

use CodeSurface\Pack\Pack;
use CodeSurface\Pack\Packs;

/**
 * Versioned lexical patterns. Any change to these lists bumps the extractor version.
 */
final class Patterns
{
    public const API_MAX_SEGMENTS = 4;

    /**
     * Global API objects, named by the rule packs (Pack::apiRoots()) and by known packs that are not installed, so data
     * is the same with and without them.
     *
     * @return list<string>
     */
    public static function apiRoots(): array
    {
        $roots = Packs::merge(static fn (Pack $p): array => $p->apiRoots());
        foreach (Packs::missing() as $pack) {
            array_push($roots, ...$pack['api_roots']);
        }
        sort($roots, SORT_STRING | SORT_FLAG_CASE);
        return $roots;
    }

    /** Native DOM events, excluded so the kind lists only custom events. */
    public const NATIVE_EVENTS = [
        'abort', 'animationend', 'animationiteration', 'animationstart', 'auxclick', 'beforeinput', 'beforeunload', 'blur',
        'cancel', 'canplay', 'change', 'click', 'close', 'compositionend', 'compositionstart', 'contextmenu', 'copy', 'cut',
        'dblclick', 'domcontentloaded', 'drag', 'dragend', 'dragenter', 'dragleave', 'dragover', 'dragstart', 'drop',
        'ended', 'error', 'focus', 'focusin', 'focusout', 'formdata', 'hashchange', 'input', 'invalid', 'keydown',
        'keypress', 'keyup', 'load', 'loadeddata', 'loadedmetadata', 'message', 'mousedown', 'mouseenter', 'mouseleave',
        'mousemove', 'mouseout', 'mouseover', 'mouseup', 'offline', 'online', 'pagehide', 'pageshow', 'paste', 'pause',
        'play', 'playing', 'pointercancel', 'pointerdown', 'pointerenter', 'pointerleave', 'pointermove', 'pointerout',
        'pointerover', 'pointerup', 'popstate', 'readystatechange', 'reset', 'resize', 'scroll', 'scrollend', 'select',
        'selectionchange', 'storage', 'submit', 'toggle', 'touchcancel', 'touchend', 'touchmove', 'touchstart',
        'transitionend', 'unload', 'visibilitychange', 'wheel',
    ];

    public static function isNative(string $event): bool
    {
        return in_array(strtolower($event), self::NATIVE_EVENTS, true);
    }
}
