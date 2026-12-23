<?php

declare(strict_types=1);

namespace CodeSurface\Source;

/**
 * Options for git commands that talk to another repository (clone, fetch, pull, ls-remote). For a local path or a
 * `file://` URL, git runs `git-upload-pack` in that repository as a separate process and checks its ownership there:
 * a root-owned repo (the instances' copies of magento-sources.git) fails with "dubious ownership" for magento or ai,
 * and `-c safe.directory` / GIT_CONFIG_* of the calling git do not reach that process. So the upload-pack command
 * itself trusts the repo (`--upload-pack='git -c safe.directory=* upload-pack'`), and clones use `--no-local`, because a
 * local clone copies objects without upload-pack and checks ownership itself. Network remotes are left as they are.
 */
final class GitTransport
{
    public const UPLOAD_PACK = 'git -c safe.directory=* upload-pack';

    public static function isLocal(string $url): bool
    {
        return str_starts_with($url, '/') || str_starts_with($url, 'file://') || str_starts_with($url, './') || str_starts_with($url, '../') || is_dir($url);
    }

    /** @return list<string> options to put before the remote */
    public static function options(string $url, bool $clone = false): array
    {
        if (!self::isLocal($url)) {
            return [];
        }
        return ['--upload-pack=' . self::UPLOAD_PACK, ...($clone ? ['--no-local'] : [])];
    }
}
