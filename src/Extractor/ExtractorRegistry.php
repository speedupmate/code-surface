<?php

declare(strict_types=1);

namespace CodeSurface\Extractor;

/**
 * Orders extractors topologically by dependsOn(), ties by id.
 */
final class ExtractorRegistry
{
    /** @var array<string, Extractor> */
    private array $byId = [];

    /** @param iterable<Extractor> $extractors */
    public function __construct(iterable $extractors)
    {
        foreach ($extractors as $e) {
            if (isset($this->byId[$e->id()])) {
                throw new \InvalidArgumentException("Duplicate extractor id '{$e->id()}'");
            }
            $this->byId[$e->id()] = $e;
        }
        foreach ($this->byId as $e) {
            foreach ($e->dependsOn() as $dep) {
                if (!isset($this->byId[$dep])) {
                    throw new \InvalidArgumentException("Extractor '{$e->id()}' depends on unknown extractor '$dep'");
                }
            }
        }
        $this->ordered(array_keys($this->byId));
    }

    /** @return array<string, int> id => version, sorted by id */
    public function versions(): array
    {
        $v = array_map(static fn (Extractor $e): int => $e->version(), $this->byId);
        ksort($v, SORT_STRING);
        return $v;
    }

    /**
     * @param list<string>|null $only ids to run; their dependencies are added
     * @return list<Extractor>
     */
    public function ordered(?array $only = null): array
    {
        $wanted = [];
        $stack = $only ?? array_keys($this->byId);
        while ($stack !== []) {
            $id = array_pop($stack);
            if (!isset($this->byId[$id])) {
                throw new \InvalidArgumentException("Unknown extractor '$id'");
            }
            if (!isset($wanted[$id])) {
                $wanted[$id] = true;
                array_push($stack, ...$this->byId[$id]->dependsOn());
            }
        }
        $result = [];
        $done = [];
        while (count($result) < count($wanted)) {
            $ready = [];
            foreach (array_keys($wanted) as $id) {
                if (isset($done[$id])) {
                    continue;
                }
                $deps = $this->byId[$id]->dependsOn();
                if (array_diff($deps, array_keys($done)) === []) {
                    $ready[] = $id;
                }
            }
            if ($ready === []) {
                throw new \InvalidArgumentException('Extractor dependency cycle among: ' . implode(', ', array_diff(array_keys($wanted), array_keys($done))));
            }
            sort($ready, SORT_STRING);
            $id = $ready[0];
            $done[$id] = true;
            $result[] = $this->byId[$id];
        }
        return $result;
    }
}
