<?php

declare(strict_types=1);

namespace CodeSurface\Source;

use Symfony\Component\Process\Process;

/**
 * A git folder of our own through which another repository is read: its objects, refs and HEAD, but never its `config`,
 * `hooks` or `info`. Git runs commands that a repository's config names (filters of `archive`, `ext::` remotes,
 * `uploadpack`, fetches of a partial clone) and its hooks, so a clone somebody else can write to must not be opened
 * directly. The folder (mode 0700, in the temp folder) holds links to `refs`, `packed-refs` and `shallow`; objects are
 * read in place. One per repository and process; removed when the process ends.
 */
final class GitView
{
    /** Remotes git may talk to; `ext::` and other helpers never. */
    public const PROTOCOLS = 'file:git:http:https:ssh';

    /** @var array<string, self> */
    private static array $views = [];

    private function __construct(private readonly string $dir, private readonly string $gitDir, private readonly string $commonDir)
    {
    }

    public static function of(string $repository): self
    {
        [$gitDir, $common] = self::locate($repository);
        $view = self::$views[$gitDir] ?? null;
        if ($view === null || !is_dir($view->dir)) {
            $view = self::$views[$gitDir] = new self(self::create($common), $gitDir, $common);
        }
        $view->head();
        return $view;
    }

    /** @return array<string, string> environment for git commands on the repository */
    public function env(): array
    {
        return ['GIT_DIR' => $this->dir, 'GIT_OBJECT_DIRECTORY' => $this->commonDir . '/objects', 'GIT_ALLOW_PROTOCOL' => self::PROTOCOLS,
            'GIT_TERMINAL_PROMPT' => '0', 'LC_ALL' => 'C'];
    }

    /**
     * Before git writes refs or objects: they must not lead out of the repository through links. Checked once, before
     * the write: whoever can add links during it can write the repository anyway.
     */
    public function assertWritesStayInside(): self
    {
        $paths = [];
        foreach (['objects', 'refs', 'packed-refs', 'shallow'] as $name) {
            $paths[] = "{$this->commonDir}/$name";
        }
        foreach (glob("{$this->commonDir}/objects/*") ?: [] as $dir) {
            $paths[] = $dir;
        }
        $links = array_filter($paths, 'is_link');
        if ($links === []) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$this->commonDir}/refs", \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $f) {
                if ($f->isLink()) {
                    $links[] = $f->getPathname();
                }
            }
        }
        return $links === [] ? $this : throw new GitError(reset($links) . ' is a link: refusing to write there');
    }

    /** Folder of the index of the repository's work tree. */
    public function gitDir(): string
    {
        return $this->gitDir;
    }

    /** One value of the repository's config, read as text (no includes, nothing it names is run). */
    public function config(string $key): ?string
    {
        return self::read($this->commonDir . '/config', $key);
    }

    /** @return array{0: string, 1: string} the git folder, and the one that holds objects and refs (differs in a worktree) */
    private static function locate(string $repository): array
    {
        $git = $repository . '/.git';
        if (is_file($git) && preg_match('~^gitdir:\s*(.+?)\s*$~', (string) file_get_contents($git), $m) === 1) {
            $git = str_starts_with($m[1], '/') ? $m[1] : "$repository/{$m[1]}";
        } elseif (!is_dir($git)) {
            $git = $repository;
        }
        $git = (string) realpath($git);
        if ($git === '' || !is_file("$git/HEAD")) {
            throw new GitError("Not a git repository: $repository");
        }
        $common = is_file("$git/commondir") ? trim((string) file_get_contents("$git/commondir")) : $git;
        $common = (string) realpath(str_starts_with($common, '/') ? $common : "$git/$common");
        if ($common === '' || !is_dir("$common/objects") || !is_dir("$common/refs")) {
            throw new GitError("Not a git repository: $repository");
        }
        if (self::read("$common/config", 'extensions.refstorage') !== null) {
            throw new GitError("Refs of $repository are not stored as files: not supported");
        }
        return [$git, $common];
    }

    private static function create(string $common): string
    {
        $dir = (string) realpath(sys_get_temp_dir()) . '/code-surface-git-' . bin2hex(random_bytes(8));
        if (!mkdir($dir, 0700)) {
            throw new \RuntimeException("Cannot create $dir");
        }
        MaterialisedVersion::track($dir);
        $sha256 = strtolower((string) self::read("$common/config", 'extensions.objectformat')) === 'sha256';
        file_put_contents("$dir/config", "[core]\n\trepositoryformatversion = 1\n\tbare = true\n" . ($sha256 ? "[extensions]\n\tobjectFormat = sha256\n" : ''));
        foreach (['refs', 'packed-refs', 'shallow'] as $name) {
            symlink("$common/$name", "$dir/$name");
        }
        return $dir;
    }

    /** HEAD is a copy (git refuses a linked one), brought up to date before each use. */
    private function head(): void
    {
        $head = (string) file_get_contents($this->gitDir . '/HEAD');
        if (!is_file($this->dir . '/HEAD') || file_get_contents($this->dir . '/HEAD') !== $head) {
            file_put_contents($this->dir . '/HEAD', $head);
        }
    }

    private static function read(string $file, string $key): ?string
    {
        if (!is_file($file)) {
            return null;
        }
        $p = new Process(['git', 'config', '--file', $file, '--get', $key], '/', ['LC_ALL' => 'C']);
        $p->run();
        $value = trim($p->getOutput());
        return $p->isSuccessful() && $value !== '' ? $value : null;
    }
}
