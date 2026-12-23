<?php

declare(strict_types=1);

namespace CodeSurface\Store;

/**
 * Locks of one store generation: one lock file per snapshot or diff under `b<N>/.locks/`, so two processes
 * (an MCP call and a warm run, or two checks) never build or write the same snapshot or diff at once, while different
 * ones build in parallel. The second process waits up to the timeout, then sees what the first wrote.
 */
final class StoreLock
{
    public function __construct(private readonly string $storeRoot, private readonly int $generation, private readonly int $timeoutSeconds)
    {
    }

    /**
     * Runs $fn holding the lock for $key (e.g. `snapshot:vendor/pkg@1.0.0`).
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function run(string $key, callable $fn): mixed
    {
        $dir = rtrim($this->storeRoot, '/') . '/b' . $this->generation . '/.locks';
        if (!is_dir($dir)) {
            @mkdir($dir, 02775, true);
            @chmod($dir, 02775);
        }
        $file = $dir . '/' . substr(hash('sha256', $key), 0, 24) . '.lock';
        $new = !file_exists($file);
        $h = @fopen($file, 'c');
        if ($h === false) {
            throw new \RuntimeException("Cannot open the store lock $file for $key");
        }
        if ($new) {
            @chmod($file, 0664); // every writer of the data folder takes it
        }
        try {
            $deadline = microtime(true) + $this->timeoutSeconds;
            while (!flock($h, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    throw new StoreBusy("Another process is building $key (waited {$this->timeoutSeconds} s; store_lock_timeout)");
                }
                usleep(100000);
            }
            try {
                return $fn();
            } finally {
                flock($h, LOCK_UN);
            }
        } finally {
            fclose($h);
        }
    }
}
