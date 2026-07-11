<?php

declare(strict_types=1);

namespace App\Scanner\Sbom;

use App\Scanner\Versions\Ecosystem;

class PackageLockParser
{
    private const NODE_MODULES = 'node_modules/';

    /**
     * @return Package[]
     */
    public function parse(string $contents): array
    {
        $data = json_decode($contents, true);
        if (! is_array($data)) {
            return [];
        }

        if (isset($data['packages']) && is_array($data['packages'])) {
            return $this->fromPackagesMap($data['packages']);
        }

        if (isset($data['dependencies']) && is_array($data['dependencies'])) {
            return $this->fromDependencies($data['dependencies']);
        }

        return [];
    }

    /**
     * @param  array<string,mixed>  $packages
     * @return Package[]
     */
    private function fromPackagesMap(array $packages): array
    {
        $out = [];

        foreach ($packages as $path => $meta) {
            if ($path === '' || ! is_array($meta) || ! isset($meta['version'])) {
                continue;
            }

            $pos = strrpos((string) $path, self::NODE_MODULES);
            if ($pos === false) {
                continue;
            }

            $name = substr((string) $path, $pos + strlen(self::NODE_MODULES));
            if ($name === '') {
                continue;
            }

            $out[] = new Package(Ecosystem::Npm, $name, (string) $meta['version']);
        }

        return $out;
    }

    /**
     * @param  array<string,mixed>  $dependencies
     * @return Package[]
     */
    private function fromDependencies(array $dependencies): array
    {
        $out = [];

        foreach ($dependencies as $name => $meta) {
            if (! is_array($meta)) {
                continue;
            }

            if (isset($meta['version'])) {
                $out[] = new Package(Ecosystem::Npm, (string) $name, (string) $meta['version']);
            }

            if (isset($meta['dependencies']) && is_array($meta['dependencies'])) {
                $out = array_merge($out, $this->fromDependencies($meta['dependencies']));
            }
        }

        return $out;
    }
}
