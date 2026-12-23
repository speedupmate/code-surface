<?php

declare(strict_types=1);

namespace CodeSurface\Core;

/**
 * The shop's installed Magento: release from `magento/product-community-edition` (or the
 * product of a Distribution, labelled `<id>-<version>`) and each core package's version and folder, read
 * from `<app-root>/vendor/composer/installed.json` (read-only). Its packages are also found under the magento/*
 * names they replace.
 */
final class InstalledCore
{
    /** @var array<string, array{version: string, path: string}> */
    private array $packages = [];
    public readonly ?string $productVersion;
    /** `magento` or a Distribution's id */
    public readonly string $distribution;
    /** `open-source`, or `commerce` for Adobe Commerce (magento/product-enterprise-edition) */
    public readonly string $edition;
    /** @var array<string, string> replaced name (magento/module-quote) => installed provider (mage-os/module-quote) */
    private array $replaced = [];

    public function __construct(private readonly string $appRoot)
    {
        $file = $appRoot . '/vendor/composer/installed.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $list = is_array($data) ? ($data['packages'] ?? $data) : [];
        $product = null;
        $distribution = Distributions::MAGENTO;
        $edition = 'open-source';
        $distributions = Distributions::all();
        foreach ($list as $p) {
            if (!is_array($p) || !isset($p['name'], $p['version'])) {
                continue;
            }
            if ($p['name'] === 'magento/product-community-edition') {
                $product = (string) $p['version'];
            }
            if ($p['name'] === 'magento/product-enterprise-edition') {
                $edition = 'commerce';
            }
            $own = null;
            foreach ($distributions as $d) {
                if ($p['name'] === $d->product()) {
                    $product = $d->id() . '-' . $p['version'];
                    $distribution = $d->id();
                }
                $own = str_starts_with($p['name'], $d->vendor()) ? $d : $own;
            }
            if ($own !== null) {
                foreach (array_keys((array) ($p['replace'] ?? [])) as $replaced) {
                    $this->replaced[$replaced] = $p['name'];
                }
            }
            if ($own !== null || str_starts_with($p['name'], 'magento/')) {
                $path = isset($p['install-path']) ? realpath($appRoot . '/vendor/composer/' . $p['install-path']) : false;
                $this->packages[$p['name']] = ['version' => (string) $p['version'], 'path' => $path === false ? $appRoot . '/vendor/' . $p['name'] : $path];
            }
        }
        $this->productVersion = $product;
        $this->distribution = $distribution;
        $this->edition = $edition;
    }

    /** @return array{version: string, path: string}|null */
    public function package(string $name): ?array
    {
        return $this->packages[$name] ?? (isset($this->replaced[$name]) ? ($this->packages[$this->replaced[$name]] ?? null) : null);
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->packages);
    }
}
