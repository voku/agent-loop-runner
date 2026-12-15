<?php

declare(strict_types=1);

namespace voku\AgentLoopRunner\Diagnostics;

use JsonException;
use RuntimeException;

/**
 * Advisory, read-only check that the installed Composer packages match `composer.lock`.
 *
 * A checkout whose branch changed, or a worktree that reused an older install, can run
 * validation against a stale `vendor/`. This compares each locked package's version and
 * source reference with `vendor/composer/installed.json`. A `--no-dev` install is compared
 * against the production packages only. The result is an observation, not authority: it
 * never changes an exit code, and nothing is installed or repaired.
 */
final readonly class DependencyLockInspector
{
    public const OK = 'ok';
    public const DRIFT = 'drift';
    public const NOT_INSTALLED = 'not_installed';
    public const NO_LOCK = 'no_lock';
    public const NOT_INSPECTABLE = 'not_inspectable';

    /** Each list in a drift report names at most this many packages; the counts stay exact. */
    public const MAX_LISTED = 20;

    public const REPAIR = 'composer install';

    /**
     * @return array{status: string, reason?: string, repair?: string, missing_count?: int, changed_count?: int, unexpected_count?: int, missing?: list<string>, changed?: list<array{name: string, locked: string, installed: string}>, unexpected?: list<string>}
     */
    public function inspect(string $projectRoot): array
    {
        $lockPath = $projectRoot . '/composer.lock';
        if (!is_file($lockPath)) {
            return ['status' => self::NO_LOCK, 'reason' => 'composer.lock is absent'];
        }

        try {
            $vendorDir = $this->vendorDir($projectRoot);
            $lock = $this->readJson($lockPath);
        } catch (RuntimeException $exception) {
            return ['status' => self::NOT_INSPECTABLE, 'reason' => $exception->getMessage()];
        }
        $installedPath = $projectRoot . '/' . $vendorDir . '/composer/installed.json';
        if (!is_file($installedPath)) {
            return [
                'status' => self::NOT_INSTALLED,
                'reason' => $vendorDir . '/composer/installed.json is absent',
                'repair' => self::REPAIR,
            ];
        }

        try {
            $installed = $this->readJson($installedPath);
            // Composer 2 wraps the list and records whether dev packages were installed. A bare list
            // (Composer 1) does not say, so a missing dev package could be a correct --no-dev install.
            if (array_is_list($installed) || !array_key_exists('dev', $installed) || !is_bool($installed['dev'])) {
                throw new RuntimeException($vendorDir . '/composer/installed.json does not record whether dev packages were installed');
            }
            $installedPackages = $installed['packages'] ?? null;
            $devInstalled = $installed['dev'];
            if (!array_key_exists('packages', $lock)) {
                throw new RuntimeException('composer.lock has no packages list');
            }
            $locked = $this->packages($lock['packages'], 'composer.lock packages');
            if ($devInstalled) {
                $locked += $this->packages($lock['packages-dev'] ?? [], 'composer.lock packages-dev');
            }
            $present = $this->packages($installedPackages, $vendorDir . '/composer/installed.json packages');
        } catch (RuntimeException $exception) {
            return ['status' => self::NOT_INSPECTABLE, 'reason' => $exception->getMessage()];
        }

        $missing = array_keys(array_diff_key($locked, $present));
        $unexpected = array_keys(array_diff_key($present, $locked));
        $changed = [];
        foreach (array_intersect_key($locked, $present) as $name => $lockedPackage) {
            $installedPackage = $present[$name];
            if (
                $lockedPackage['version'] !== $installedPackage['version']
                || (
                    $lockedPackage['reference'] !== null
                    && $installedPackage['reference'] !== null
                    && $lockedPackage['reference'] !== $installedPackage['reference']
                )
            ) {
                $changed[] = [
                    'name' => $name,
                    'locked' => $this->describe($lockedPackage),
                    'installed' => $this->describe($installedPackage),
                ];
            }
        }
        if ($missing === [] && $unexpected === [] && $changed === []) {
            return ['status' => self::OK];
        }
        sort($missing, SORT_STRING);
        sort($unexpected, SORT_STRING);
        usort($changed, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return [
            'status' => self::DRIFT,
            'repair' => self::REPAIR,
            'missing_count' => count($missing),
            'changed_count' => count($changed),
            'unexpected_count' => count($unexpected),
            'missing' => array_slice($missing, 0, self::MAX_LISTED),
            'changed' => array_slice($changed, 0, self::MAX_LISTED),
            'unexpected' => array_slice($unexpected, 0, self::MAX_LISTED),
        ];
    }

    /** @throws RuntimeException when composer.json sets a vendor-dir this check cannot resolve safely */
    private function vendorDir(string $projectRoot): string
    {
        $manifestPath = $projectRoot . '/composer.json';
        if (!is_file($manifestPath)) {
            return 'vendor';
        }
        $config = $this->readJson($manifestPath)['config'] ?? null;
        $vendorDir = is_array($config) ? ($config['vendor-dir'] ?? 'vendor') : 'vendor';
        if (
            !is_string($vendorDir)
            || preg_match('~\A[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)*\z~', $vendorDir) !== 1
            || in_array('..', explode('/', $vendorDir), true)
        ) {
            throw new RuntimeException('composer.json config.vendor-dir is not a plain relative path');
        }

        return $vendorDir;
    }

    /**
     * @return array<mixed>
     * @throws RuntimeException
     */
    private function readJson(string $path): array
    {
        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException(basename($path) . ' could not be read');
        }
        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException(basename($path) . ' is not valid JSON: ' . $exception->getMessage());
        }
        if (!is_array($data)) {
            throw new RuntimeException(basename($path) . ' is not a JSON object or list');
        }

        return $data;
    }

    /**
     * @return array<string, array{version: string, reference: string|null}>
     * @throws RuntimeException
     */
    private function packages(mixed $packages, string $label): array
    {
        if (!is_array($packages) || !array_is_list($packages)) {
            throw new RuntimeException($label . ' is not a list');
        }
        $byName = [];
        foreach ($packages as $package) {
            if (!is_array($package) || !is_string($package['name'] ?? null) || !is_string($package['version'] ?? null)) {
                throw new RuntimeException($label . ' has an entry without a name or version');
            }
            // A Composer package name is vendor/name; the slash also keeps it from becoming an integer map key.
            if (preg_match('~\A[^/\s]+/[^/\s]+\z~', $package['name']) !== 1) {
                throw new RuntimeException($label . ' has an entry whose name is not vendor/name');
            }
            $byName[strtolower($package['name'])] = [
                'version' => $package['version'],
                'reference' => $this->reference($package),
            ];
        }

        return $byName;
    }

    /**
     * The source reference, else the dist reference; null when neither is a non-empty string.
     *
     * @param array<mixed> $package
     */
    private function reference(array $package): ?string
    {
        foreach (['source', 'dist'] as $origin) {
            $part = $package[$origin] ?? null;
            if (is_array($part) && is_string($part['reference'] ?? null) && $part['reference'] !== '') {
                return $part['reference'];
            }
        }

        return null;
    }

    /** @param array{version: string, reference: string|null} $package */
    private function describe(array $package): string
    {
        return $package['reference'] === null
            ? $package['version']
            : $package['version'] . ' (' . substr($package['reference'], 0, 12) . ')';
    }
}
