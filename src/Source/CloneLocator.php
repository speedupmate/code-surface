<?php

declare(strict_types=1);

namespace CodeSurface\Source;

/**
 * Finds the clone whose HEAD:composer.json declares a package: a configured path for that package first
 * (`clone_paths`), else the one git checkout in the clone folders (`clones`, default <app>/local-packages) that
 * declares it. Clones are only read (GitReader).
 */
final class CloneLocator
{
    /** @var array<string, string>|null clone path => package name */
    private ?array $names = null;

    /** @var list<string> */
    private readonly array $folders;

    /**
     * @param string|list<string> $folders
     * @param array<string, string> $clonePaths package => clone path
     */
    public function __construct(string|array $folders, private readonly ?string $exclude = null, private readonly array $clonePaths = [])
    {
        $this->folders = array_values((array) $folders);
    }

    public function locate(string $package, ?string $explicitClone = null): string
    {
        if ($explicitClone !== null) {
            $path = realpath($explicitClone);
            if ($path === false || !self::isGitRepo($path)) {
                throw new \InvalidArgumentException("--clone is not a git repository: $explicitClone");
            }
            return $path;
        }
        if (isset($this->clonePaths[$package])) {
            $path = realpath($this->clonePaths[$package]);
            if ($path === false || !self::isGitRepo($path)) {
                throw new \RuntimeException("clone_paths names {$this->clonePaths[$package]} for $package, which is not a git repository");
            }
            return $path;
        }
        $matches = array_keys(array_filter($this->names(), static fn (string $n): bool => $n === $package));
        if (count($matches) !== 1) {
            throw new \RuntimeException(sprintf(
                "%s clones provide %s under %s (set clone_paths in the config file, or CODE_SURFACE_CLONES). Candidates: %s",
                $matches === [] ? 'No' : count($matches),
                $package,
                implode(', ', $this->folders) ?: '(no clone folders)',
                implode(', ', array_map(static fn (string $p, string $n): string => basename($p) . " ($n)", array_keys($this->names()), $this->names())),
            ));
        }
        return $matches[0];
    }

    /** @return array<string, string> */
    public function names(): array
    {
        if ($this->names !== null) {
            return $this->names;
        }
        $this->names = [];
        $exclude = $this->exclude !== null ? realpath($this->exclude) : false;
        foreach ($this->folders as $folder) foreach (is_dir($folder) ? (scandir($folder) ?: []) : [] as $entry) {
            $path = realpath($folder . '/' . $entry);
            if ($entry === '.' || $entry === '..' || $path === false || $path === $exclude || isset($this->names[$path]) || !self::isGitRepo($path)) {
                continue;
            }
            $json = (new GitReader($path))->tryRun('show', 'HEAD:composer.json');
            $name = $json === null ? null : (json_decode($json, true)['name'] ?? null);
            if (is_string($name)) {
                $this->names[$path] = $name;
            }
        }
        ksort($this->names, SORT_STRING);
        return $this->names;
    }

    private static function isGitRepo(string $path): bool
    {
        return is_dir($path) && file_exists($path . '/.git');
    }
}
