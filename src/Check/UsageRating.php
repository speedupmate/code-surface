<?php

declare(strict_types=1);

namespace CodeSurface\Check;

/**
 * What a changed item means for the one place that uses it. The diff rates a change for the worst usage and knows one
 * package; here the extension's own code and the to-versions of all checked packages are known as well:
 *
 * - a member that left its class is still there when the used class inherits it from elsewhere;
 * - an override breaks only when PHP refuses it next to the new method, whatever the change looks like;
 * - a plugin breaks when its method can no longer be intercepted, or takes parameters that are gone;
 * - a layout element that one package no longer declares may be declared by another;
 * - a template that moved to view/base still has the same name.
 */
final class UsageRating
{
    private const RANK = ['additive' => 0, 'possibly-breaking' => 1, 'breaking' => 2];

    /** Changes of a method that comparing the signatures decides, for code that overrides or intercepts it. */
    private const BY_SIGNATURE = [
        'php-api.interface.method-added', 'php-api.method.added', 'php-api.method.abstract-added', 'php-api.method.removed', 'php-api.method.visibility-narrowed',
        'php-api.method.visibility-widened', 'php-api.method.static-changed', 'php-api.method.became-final', 'php-api.method.flag-relaxed',
        'php-api.method.return-type-changed', 'php-api.method.param-added-required', 'php-api.method.param-added-optional', 'php-api.method.param-removed',
        'php-api.method.param-renamed', 'php-api.method.param-type-changed', 'php-api.method.param-default-removed', 'php-api.method.param-default-added',
        'php-api.method.param-byref-or-variadic-changed', 'php-api.method.param-promotion-changed', 'php-api.member.doc-changed', 'php-api.member.moved-to-ancestor',
    ];

    private readonly SignatureFit $fit;

    public function __construct(private readonly CallerAwareRating $callers, private readonly NewVersion $new)
    {
        $this->fit = new SignatureFit($new->isA(...));
    }

    /**
     * @param array<string, mixed> $item diff item
     * @return array{0: string, 1: ?string} severity, and the reason when it is not the diff's
     */
    public function rate(array $item, Usage $u): array
    {
        [$severity, $reason] = $this->callers->rate($item, $u->usage, $u->call['args'] ?? null);
        foreach (\CodeSurface\Pack\Packs::active() as $pack) {
            $own = $pack->usageRating($item, $u, $this->new);
            if ($own !== null) {
                return $own;
            }
        }
        [$type, $rest] = explode(':', (string) $item['key'], 2) + [1 => ''];
        if ($item['kind'] === 'layout' && $type === 'element' && $u->how === 'layout-reference') {
            return $this->element($rest, $u, $item['change'] === 'removed') ?? [$severity, $reason];
        }
        if ($item['kind'] === 'templates' && $type === 'template' && $item['change'] === 'removed') {
            return $this->movedTemplate($rest, $u) ?? [$severity, $reason];
        }
        if ($item['kind'] !== 'php-api') {
            return [$severity, $reason];
        }
        if ($type === 'class' && $item['change'] === 'removed') {
            $now = $this->new->className($rest);
            return $now !== null && $now !== $rest ? [$severity, "now named $now: only the case differs, but the class is loaded from a file of that name"] : [$severity, $reason];
        }
        $magic = ($item['before']['attributes']['magic'] ?? false) === true || ($item['after']['attributes']['magic'] ?? false) === true;
        if ($u->receiver === null || $magic || !in_array($type, ['method', 'const', 'case', 'property'], true)) {
            return [$severity, $reason];
        }
        $name = substr($rest, (int) strrpos($rest, '::') + 2);
        if ($type === 'property') {
            return $item['change'] === 'removed' ? $this->property($u, ltrim($name, '$'), $severity, $reason) : [$severity, $reason];
        }
        if ($type !== 'method') {
            return $item['change'] === 'removed' ? $this->movedConst($u->receiver, $name) ?? $this->unknownLine($u->receiver, $severity, $reason) : [$severity, $reason];
        }
        return match (true) {
            // a constructor of its own passes values on to the parent's: what counts is that call
            strtolower($name) === '__construct' => $u->own !== null ? $this->callers->rate($item, \CodeSurface\Diff\Usage::Call) : [$severity, $reason],
            $u->plugin !== [] => $this->plugin($item, $u, $name, $severity, $reason),
            $u->own !== null => $this->override($item, $u, $name, $severity, $reason),
            $item['change'] === 'removed' => $this->movedCall($item, $u, $name, $severity, $reason),
            default => [$severity, $reason],
        };
    }

    /** @return array{0: string, 1: ?string}|null */
    private function movedConst(string $class, string $name): ?array
    {
        $now = $this->new->member($class, $name, 'const');
        return $now === null ? null : ['additive', 'still there, now declared as ' . self::member($now)];
    }

    /** @return array{0: string, 1: ?string} */
    private function property(Usage $u, string $name, string $severity, ?string $reason): array
    {
        $now = $this->new->member((string) $u->receiver, $name, 'property');
        if ($now !== null) {
            return ['additive', 'still there, now declared as ' . self::member($now)];
        }
        if ($severity === 'breaking' && ($u->call['written'] ?? false)) {
            return ['possibly-breaking', 'the extension sets it itself: PHP then creates the property, which is deprecated since PHP 8.2'];
        }
        return $this->unknownLine((string) $u->receiver, $severity, $reason);
    }

    /** A removed member of a class whose line leads out of the checked packages may still be inherited. @return array{0: string, 1: ?string} */
    private function unknownLine(string $class, string $severity, ?string $reason): array
    {
        if ($severity !== 'breaking' || $this->new->className($class) === null || ($missing = $this->new->missing($class)) === []) {
            return [$severity, $reason];
        }
        return ['possibly-breaking', 'may be inherited from ' . implode(', ', array_slice($missing, 0, 3)) . ', which is not in the checked packages'];
    }

    /** @return array{0: string, 1: ?string} */
    private function movedCall(array $item, Usage $u, string $name, string $severity, ?string $reason): array
    {
        $now = $this->new->member((string) $u->receiver, $name);
        if ($now === null) {
            return $this->unknownLine((string) $u->receiver, $severity, $reason);
        }
        $where = 'still there, now declared as ' . self::member($now);
        // for a caller the new method has to stand in for the old one; that it is final does not matter to a call
        $before = ['final' => false] + $item['before']['attributes'];
        if (($u->call['args'] ?? null) !== null) {
            $before['params'] = array_slice($before['params'], 0, $u->call['args']);
        }
        // the last arguments of a call may have no parameter any more: PHP ignores them
        $left = CallerAwareRating::lastRemoved($before['params'], $now['attributes']['params'] ?? null);
        if ($left !== null) {
            $before['params'] = array_slice($before['params'], 0, $left);
        }
        if (($u->call['result'] ?? true) === false) {
            $before['return_type'] = null;
        }
        [$fits, $why, $part] = $this->fit->fits(['final' => false] + $now['attributes'], $before);
        if ($fits === true || ($part === 'visibility' && $u->how === 'inherited-call')) {
            return $left === null ? ['additive', $where] : ['possibly-breaking', "$where; PHP ignores the extra argument, the method no longer uses it"];
        }
        return [$fits === false && in_array($part, ['params', 'static', 'visibility'], true) ? 'breaking' : 'possibly-breaking', "$where; before, $why"];
    }

    /** @return array{0: string, 1: ?string} */
    private function override(array $item, Usage $u, string $name, string $severity, ?string $reason): array
    {
        $now = $this->new->member((string) $u->receiver, $name);
        if ($now === null) {
            return $this->unknownLine((string) $u->receiver, $severity, $reason);
        }
        $own = (array) $u->own;
        [$fits, $why] = $this->fit->fits($own, $now['attributes']);
        if ($fits !== true && isset($item['before']['attributes']) && $this->fit->fits($own, $item['before']['attributes'])[0] === false) {
            return [$severity, $reason]; // no change of this upgrade: PHP would refuse it before, too
        }
        if ($fits === true) {
            $rest = $this->otherChanges($item, $u);
            return $severity === 'additive' ? [$severity, $reason] : [$rest, $rest === $severity ? $reason : 'the override fits ' . self::member($now) . ' of the new version'];
        }
        $what = "in the new version, $why (" . self::member($now) . ')';
        return $fits === false ? ['breaking', "PHP refuses the override: $what"] : ['possibly-breaking', "depends on a class that is not in the checked packages: $what"];
    }

    /** @return array{0: string, 1: ?string} */
    private function plugin(array $item, Usage $u, string $name, string $severity, ?string $reason): array
    {
        $now = $this->new->member((string) $u->receiver, $name);
        if ($now === null) {
            return $this->unknownLine((string) $u->receiver, $severity, $reason);
        }
        $a = $now['attributes'];
        foreach (['final' => $a['final'] ?? false, 'static' => $a['static'] ?? false, 'not public' => ($a['visibility'] ?? 'public') !== 'public'] as $what => $is) {
            if ($is) {
                return ['breaking', 'the plugin no longer runs: ' . self::member($now) . " is $what"];
            }
        }
        $params = array_values($a['params'] ?? []);
        $before = isset($item['before']['attributes']) ? array_values($item['before']['attributes']['params'] ?? []) : $params;
        foreach ($u->plugin as $listener => $own) {
            $kind = strtolower((string) preg_replace('~^(before|after|around).*$~i', '$1', $listener));
            $ownParams = array_slice(array_values($own['params'] ?? []), $kind === 'before' ? 1 : 2);
            foreach ($ownParams as $n => $o) {
                $optional = ($o['variadic'] ?? false) || ($o['default'] ?? null) !== null;
                $given = $params[$n] ?? null;
                if ($given === null) {
                    if (!$optional && isset($before[$n])) {
                        return ['breaking', "$listener() takes \${$o['name']}, which " . self::member($now) . ' no longer has'];
                    }
                    continue;
                }
                if (isset($before[$n]) && $before[$n]['name'] !== $given['name'] && in_array($before[$n]['name'], array_column($params, 'name'), true)) {
                    return ['breaking', "$listener() takes \${$o['name']} at a place where " . self::member($now) . " has \${$given['name']}"];
                }
                if ($this->fit->takes($o, $given) !== true && $this->fit->takes($o, $before[$n] ?? $given) !== false) {
                    return ['possibly-breaking', "$listener() takes " . SignatureFit::show($o['type'] ?? null) . " \${$o['name']}, " . self::member($now) . ' also ' . SignatureFit::show($given['type'] ?? null)];
                }
            }
        }
        $returns = $a['return_type'] ?? null;
        if ($returns !== null && isset($item['before']['attributes']) && $returns !== ($item['before']['attributes']['return_type'] ?? null)) {
            foreach ($u->plugin as $listener => $own) {
                if (preg_match('~^before~i', $listener) !== 1 && !($own['returns_result'] ?? false) && $this->fit->takes(['type' => $returns], ['type' => $own['return_type'] ?? null]) !== true) {
                    return ['possibly-breaking', self::member($now) . ' now returns ' . SignatureFit::show($returns) . ": what $listener() returns has to be that, too"];
                }
            }
        }
        $rest = $this->otherChanges($item, $u);
        return $severity === 'additive' || $rest === $severity ? [$severity, $reason] : [$rest, 'the plugin fits ' . self::member($now) . ' of the new version'];
    }

    /** The worst of the item's changes that a signature does not show. */
    private function otherChanges(array $item, Usage $u): string
    {
        $worst = 'additive';
        foreach (array_diff($item['rules'], self::BY_SIGNATURE) as $rule) {
            $impact = $this->callers->ruleImpact($rule, $item, $u->usage);
            $worst = self::RANK[$impact] > self::RANK[$worst] ? $impact : $worst;
        }
        return $worst;
    }

    /** A template that left its area for view/base: Magento still finds it under the same name. @return array{0: string, 1: string}|null */
    private function movedTemplate(string $key, Usage $u): ?array
    {
        [$area, $name] = explode('/', $key, 2) + [1 => ''];
        if ($area === 'base' || !$this->new->hasTemplate("base/$name")) {
            return null;
        }
        return $u->how === 'template-override'
            ? ['possibly-breaking', 'the template is now in view/base: the override still applies, compare it with the template there']
            : ['additive', 'still there, now in view/base'];
    }

    /** @return array{0: string, 1: ?string}|null */
    private function element(string $key, Usage $u, bool $removed): ?array
    {
        if (preg_match('~^([^/]+)/([^/]+)/([A-Za-z]+):(.+?)(?:\~\d+)?$~', $key, $m) !== 1) {
            return null;
        }
        [, $area, $handle, $type, $name] = $m;
        if ($u->layout !== null && (!in_array($area, [$u->layout['area'], 'base'], true) || !$this->new->samePage($area, $u->layout['handles'], $handle))) {
            return ['additive', "an element of another page with the same name ($area, $handle)"];
        }
        if (!$removed) {
            return null;
        }
        $now = array_values(array_filter($this->new->element($name), static fn (array $e): bool => in_array($e['area'], [$area, 'base'], true)));
        if (!in_array($type, ['block', 'container'], true)) {
            return ['additive', "the package no longer changes this element; that does not remove it" . ($now === [] ? '' : ", {$now[0]['package']} declares it in {$now[0]['handle']}")];
        }
        foreach ($now as $e) {
            if ($e['handle'] === $handle || $e['handle'] === 'default') {
                return ['additive', "still there, {$e['package']} declares it in {$e['handle']}"];
            }
        }
        return $now === [] ? null : ['possibly-breaking', "now only on pages with the handle {$now[0]['handle']}, declared by {$now[0]['package']}"];
    }

    /** @param array{key: string, attributes: array<string, mixed>, package: string} $m */
    private static function member(array $m): string
    {
        return substr($m['key'], (int) strpos($m['key'], ':') + 1);
    }
}
