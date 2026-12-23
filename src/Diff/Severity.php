<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

enum Severity: string
{
    case Additive = 'additive';
    case PossiblyBreaking = 'possibly-breaking';
    case Breaking = 'breaking';

    public function rank(): int
    {
        return match ($this) {
            self::Additive => 0,
            self::PossiblyBreaking => 1,
            self::Breaking => 2,
        };
    }

    public static function max(self ...$all): self
    {
        $max = self::Additive;
        foreach ($all as $s) {
            if ($s->rank() > $max->rank()) {
                $max = $s;
            }
        }
        return $max;
    }
}
