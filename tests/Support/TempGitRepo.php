<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Support;

use Symfony\Component\Process\Process;

/**
 * Throw-away git repository with synthetic content, under sys_get_temp_dir().
 */
final class TempGitRepo
{
    private function __construct(public readonly string $path)
    {
    }

    public static function create(?string $in = null): self
    {
        $path = ($in ?? sys_get_temp_dir()) . '/code-surface-test-' . bin2hex(random_bytes(6));
        mkdir($path, 0777, true);
        $repo = new self($path);
        $repo->git('init', '-q', '-b', 'main');
        return $repo;
    }

    public function write(string $file, string $content): self
    {
        $abs = $this->path . '/' . $file;
        if (!is_dir(dirname($abs))) {
            mkdir(dirname($abs), 0777, true);
        }
        file_put_contents($abs, $content);
        return $this;
    }

    public function delete(string $file): self
    {
        unlink($this->path . '/' . $file);
        return $this;
    }

    public function commitAndTag(string $tag): self
    {
        $this->git('add', '-A');
        $this->git('commit', '-q', '-m', "release $tag", '--allow-empty');
        $this->git('tag', $tag);
        return $this;
    }

    public function git(string ...$args): string
    {
        $p = new Process(['git', '-c', 'user.name=test', '-c', 'user.email=test@example.invalid', '-c', 'commit.gpgsign=false', ...$args], $this->path);
        $p->mustRun();
        return $p->getOutput();
    }

    public function remove(): void
    {
        self::removeDir($this->path);
    }

    public static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}
