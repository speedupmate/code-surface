<?php

declare(strict_types=1);

namespace CodeSurface\Parse\GraphQl;

/**
 * Reads a `schema.graphqls`: types, interfaces, inputs, enums, unions and scalars with their fields, arguments and directives.
 * Descriptions, `schema {}` and directive definitions are read over.
 */
final class SchemaParser
{
    private const TYPES = ['type', 'interface', 'input', 'enum', 'union', 'scalar'];

    /** @var list<array{0: string, 1: string, 2: int}> token kind (name, string, number or the sign itself), text, line */
    private array $tokens = [];
    private int $i = 0;

    /**
     * @return list<array{kind: string, name: string, line: int, implements: list<string>, members: list<string>, directives: array<string, array<string, string>>,
     *     fields: list<array{name: string, type: ?string, args: list<array{name: string, type: string, default: ?string}>, default: ?string, directives: array<string, array<string, string>>, line: int}>}>
     * @throws SchemaError
     */
    public function parse(string $schema): array
    {
        $this->tokens = self::tokens($schema);
        $this->i = 0;
        $out = [];
        while (!$this->is('end')) {
            $this->description();
            if ($this->isName('extend')) {
                $this->i++;
            }
            $line = $this->tokens[$this->i][2];
            $kind = $this->take('name');
            if (in_array($kind, self::TYPES, true)) {
                $out[] = $this->type($kind, $line);
            } elseif ($kind === 'schema') {
                $this->directives();
                $this->skip('{', '}');
            } elseif ($kind === 'directive') {
                $this->directiveDefinition();
            } else {
                throw new SchemaError("Line $line: \"$kind\" is no definition");
            }
        }
        return $out;
    }

    /** @return array{kind: string, name: string, line: int, implements: list<string>, members: list<string>, directives: array<string, array<string, string>>, fields: list<array<string, mixed>>} */
    private function type(string $kind, int $line): array
    {
        $t = ['kind' => $kind, 'name' => $this->take('name'), 'line' => $line, 'implements' => [], 'members' => [], 'directives' => [], 'fields' => []];
        if ($this->isName('implements')) {
            $this->i++;
            $this->accept('&');
            do {
                $t['implements'][] = $this->take('name');
            } while ($this->accept('&') || ($this->is('name') && !($this->tokens[$this->i + 1][0] === 'name' && in_array($this->tokens[$this->i][1], [...self::TYPES, 'extend', 'directive'], true))));
        }
        $t['directives'] = $this->directives();
        if ($kind === 'union' && $this->accept('=')) {
            $this->accept('|');
            do {
                $t['members'][] = $this->take('name');
            } while ($this->accept('|'));
        }
        if (in_array($kind, ['union', 'scalar'], true) || !$this->accept('{')) {
            return $t;
        }
        while (!$this->accept('}')) {
            $this->description();
            $f = ['name' => '', 'type' => null, 'args' => [], 'default' => null, 'directives' => [], 'line' => $this->tokens[$this->i][2]];
            $f['name'] = $this->take('name');
            if ($kind !== 'enum') {
                if ($this->accept('(')) {
                    while (!$this->accept(')')) {
                        $this->description();
                        $a = ['name' => $this->take('name')];
                        $this->take(':');
                        $f['args'][] = $a + ['type' => $this->reference(), 'default' => $this->accept('=') ? $this->value() : null];
                        $this->directives();
                    }
                }
                // Magento also reads directives before the type
                $before = $this->directives();
                $this->take(':');
                $f['type'] = $this->reference();
                $f['default'] = $this->accept('=') ? $this->value() : null;
                $f['directives'] = $before;
            }
            $f['directives'] += $this->directives();
            $t['fields'][] = $f;
        }
        return $t;
    }

    private function reference(): string
    {
        $type = $this->accept('[') ? '[' . $this->reference() . $this->take(']') : $this->take('name');
        return $type . ($this->accept('!') ? '!' : '');
    }

    /** @return array<string, array<string, string>> name => arguments as text */
    private function directives(): array
    {
        $out = [];
        while ($this->accept('@')) {
            $name = $this->take('name');
            $out[$name] = [];
            if ($this->accept('(')) {
                while (!$this->accept(')')) {
                    $arg = $this->take('name');
                    $this->take(':');
                    $out[$name][$arg] = $this->value();
                }
            }
        }
        return $out;
    }

    private function value(): string
    {
        [$kind, $text] = $this->tokens[$this->i];
        $this->i++;
        if (in_array($kind, ['name', 'string', 'number'], true)) {
            return $text;
        }
        if ($kind === '$') {
            return '$' . $this->take('name');
        }
        if ($kind === '[' || $kind === '{') {
            $parts = [];
            while (!$this->accept($kind === '[' ? ']' : '}')) {
                $parts[] = $kind === '[' ? $this->value() : $this->take('name') . $this->take(':') . ' ' . $this->value();
            }
            return $kind . implode(', ', $parts) . ($kind === '[' ? ']' : '}');
        }
        throw $this->error('a value', $this->i - 1);
    }

    private function directiveDefinition(): void
    {
        $this->take('@');
        $this->take('name');
        if ($this->is('(')) {
            $this->skip('(', ')');
        }
        if ($this->isName('repeatable')) {
            $this->i++;
        }
        $this->take('name'); // on
        $this->accept('|');
        do {
            $this->take('name');
        } while ($this->accept('|'));
    }

    private function skip(string $open, string $close): void
    {
        $this->take($open);
        for ($depth = 1; $depth > 0; $this->i++) {
            if ($this->is('end')) {
                throw $this->error($close, $this->i);
            }
            $depth += $this->is($open) ? 1 : ($this->is($close) ? -1 : 0);
        }
    }

    private function description(): void
    {
        while ($this->is('string')) {
            $this->i++;
        }
    }

    private function is(string $kind): bool
    {
        return $this->tokens[$this->i][0] === $kind;
    }

    private function isName(string $name): bool
    {
        return $this->is('name') && $this->tokens[$this->i][1] === $name;
    }

    private function accept(string $kind): bool
    {
        if (!$this->is($kind)) {
            return false;
        }
        $this->i++;
        return true;
    }

    private function take(string $kind): string
    {
        if (!$this->is($kind)) {
            throw $this->error($kind, $this->i);
        }
        return $this->tokens[$this->i++][1];
    }

    private function error(string $wanted, int $at): SchemaError
    {
        return new SchemaError("Line {$this->tokens[$at][2]}: $wanted expected, found \"{$this->tokens[$at][1]}\"");
    }

    /** @return list<array{0: string, 1: string, 2: int}> */
    private static function tokens(string $s): array
    {
        $out = [];
        $line = 1;
        $n = strlen($s);
        for ($i = str_starts_with($s, "\xEF\xBB\xBF") ? 3 : 0; $i < $n;) {
            // space, commas and comments mean nothing
            if (preg_match('~\G(?:[\s,]+|\#[^\r\n]*)+~', $s, $m, 0, $i) === 1) {
                $line += substr_count($m[0], "\n");
            } elseif (preg_match('~\G"""(.*?)(?<!\\\\)"""~s', $s, $m, 0, $i) === 1) {
                $out[] = ['string', trim($m[1]), $line];
                $line += substr_count($m[0], "\n");
            } elseif (preg_match('~\G"((?:[^"\\\\]++|\\\\.)*+)"~s', $s, $m, 0, $i) === 1) {
                $out[] = ['string', (string) preg_replace('~\\\\(["\\\\/])~', '$1', $m[1]), $line];
                $line += substr_count($m[0], "\n");
            } elseif (preg_match('~\G[A-Za-z_]\w*~', $s, $m, 0, $i) === 1) {
                $out[] = ['name', $m[0], $line];
            } elseif (preg_match('~\G-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?~', $s, $m, 0, $i) === 1) {
                $out[] = ['number', $m[0], $line];
            } elseif (preg_match('~\G[!$&()\[\]{}:=@|]~', $s, $m, 0, $i) === 1) {
                $out[] = [$m[0], $m[0], $line];
            } else {
                throw new SchemaError("Line $line: \"" . substr($s, $i, 1) . '" cannot be read');
            }
            $i += strlen($m[0]);
        }
        $out[] = ['end', 'end of file', $line];
        return $out;
    }
}
