<?php

declare(strict_types=1);

namespace CodeSurface\Package;

use CodeSurface\Snapshot\Obj;

/**
 * Read-only view of a materialised package version: root, selected files (byte order), metadata.
 */
final class PackageTree
{
    /** @var array<string, true> */
    private array $fileSet;

    /** @param list<string> $files selected tree-relative paths */
    private function __construct(
        public readonly string $root,
        public readonly PackageMetadata $metadata,
        public readonly array $files,
        private readonly FileSelector $selector,
    ) {
        $this->fileSet = array_fill_keys($files, true);
    }

    /** @param callable(string $root, list<string> $files): PackageMetadata $metadata */
    public static function fromDirectory(string $root, FileSelector $selector, callable $metadata): self
    {
        $root = rtrim($root, '/');
        if (!is_dir($root)) {
            throw new \InvalidArgumentException("Not a directory: $root");
        }
        $files = [];
        self::walk($root, '', $selector, $files);
        sort($files, SORT_STRING);
        return new self($root, $metadata($root, $files), $files, $selector);
    }

    /** @param list<string> $files */
    private static function walk(string $root, string $rel, FileSelector $selector, array &$files): void
    {
        $dir = $rel === '' ? $root : $root . '/' . $rel;
        $entries = scandir($dir);
        if ($entries === false) {
            throw new \RuntimeException("Cannot read directory $dir");
        }
        foreach ($entries as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $path = $rel === '' ? $e : $rel . '/' . $e;
            $abs = $root . '/' . $path;
            if (is_link($abs)) {
                continue;
            }
            if (is_dir($abs)) {
                self::walk($root, $path, $selector, $files);
            } elseif (is_file($abs) && !$selector->isExcluded($path)) {
                $files[] = $path;
            }
        }
    }

    public function has(string $path): bool
    {
        return isset($this->fileSet[$path]);
    }

    /** @return array<string, true> */
    public function fileSet(): array
    {
        return $this->fileSet;
    }

    public function absolute(string $path): string
    {
        return $this->root . '/' . $path;
    }

    public function read(string $path): string
    {
        if (!$this->has($path)) {
            throw new \InvalidArgumentException("Not a selected file of the tree: $path");
        }
        $c = file_get_contents($this->absolute($path));
        if ($c === false) {
            throw new \RuntimeException("Cannot read $path");
        }
        return $c;
    }

    /** @return list<string> selected files whose path matches the regex, byte order */
    public function filesMatching(string $regex): array
    {
        return array_values(array_filter($this->files, static fn (string $f): bool => preg_match($regex, $f) === 1));
    }

    /** @return list<string> */
    public function excludes(): array
    {
        return $this->selector->excludes();
    }

    /** Header "selection" block. */
    public function selection(): Obj
    {
        $counts = [];
        foreach ($this->files as $f) {
            $base = basename($f);
            $dot = strrpos($base, '.');
            $ext = $dot === false || $dot === 0 ? '(none)' : strtolower(substr($base, $dot + 1));
            $counts[$ext] = ($counts[$ext] ?? 0) + 1;
        }
        ksort($counts, SORT_STRING);
        return new Obj(['excludes' => $this->excludes(), 'files' => new Obj($counts)]);
    }
}
