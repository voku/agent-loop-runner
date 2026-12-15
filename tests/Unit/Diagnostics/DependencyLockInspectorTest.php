<?php

declare(strict_types=1);

namespace voku\AgentLoopRunner\Tests\Unit\Diagnostics;

use PHPUnit\Framework\TestCase;
use voku\AgentLoopRunner\Diagnostics\DependencyLockInspector;

final class DependencyLockInspectorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/runner-dependency-lock-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/vendor/composer', 0o775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testAnInstallMatchingTheLockIsOk(): void
    {
        $this->lock([$this->package('acme/a', '1.0.0', 'aaa')], [$this->package('acme/dev', '2.0.0', 'ddd')]);
        $this->installed([$this->package('Acme/A', '1.0.0', 'aaa'), $this->package('acme/dev', '2.0.0', 'ddd')]);

        self::assertSame(['status' => 'ok'], $this->inspect());
    }

    public function testAStaleInstallReportsChangedMissingAndUnexpectedPackagesWithTheRepair(): void
    {
        $this->lock([
            $this->package('acme/a', '1.1.0', 'new'),
            $this->package('acme/b', 'dev-main', 'b2'),
            $this->package('acme/c', '3.0.0', 'ccc'),
        ]);
        $this->installed([
            $this->package('acme/a', '1.0.0', 'old'),
            $this->package('acme/b', 'dev-main', 'b1'),
            $this->package('acme/gone', '0.1.0', 'ggg'),
        ]);

        self::assertSame([
            'status' => 'drift',
            'repair' => 'composer install',
            'missing_count' => 1,
            'changed_count' => 2,
            'unexpected_count' => 1,
            'missing' => ['acme/c'],
            'changed' => [
                ['name' => 'acme/a', 'locked' => '1.1.0 (new)', 'installed' => '1.0.0 (old)'],
                ['name' => 'acme/b', 'locked' => 'dev-main (b2)', 'installed' => 'dev-main (b1)'],
            ],
            'unexpected' => ['acme/gone'],
        ], $this->inspect());
    }

    public function testANoDevInstallIsComparedWithProductionPackagesOnly(): void
    {
        $this->lock([$this->package('acme/a', '1.0.0', 'aaa')], [$this->package('acme/dev', '2.0.0', 'ddd')]);
        $this->installed([$this->package('acme/a', '1.0.0', 'aaa')], false);

        self::assertSame(['status' => 'ok'], $this->inspect());
    }

    public function testAMissingReferenceComparesTheVersionAlone(): void
    {
        $this->lock([$this->package('acme/path', 'dev-local', null)]);
        $this->installed([$this->package('acme/path', 'dev-local', 'abc')]);

        self::assertSame(['status' => 'ok'], $this->inspect());
    }

    public function testListsAreBoundedWhileCountsStayExact(): void
    {
        $locked = [];
        for ($i = 0; $i < DependencyLockInspector::MAX_LISTED + 5; ++$i) {
            $locked[] = $this->package(sprintf('acme/p%02d', $i), '1.0.0', 'r' . $i);
        }
        $this->lock($locked);
        $this->installed([]);

        $result = $this->inspect();
        self::assertSame('drift', $result['status']);
        self::assertSame(DependencyLockInspector::MAX_LISTED + 5, $result['missing_count'] ?? null);
        $missing = $result['missing'] ?? null;
        self::assertIsArray($missing);
        self::assertCount(DependencyLockInspector::MAX_LISTED, $missing);
    }

    public function testWithoutAnInstallTheRepairIsNamed(): void
    {
        $this->lock([$this->package('acme/a', '1.0.0', 'aaa')]);

        self::assertSame([
            'status' => 'not_installed',
            'reason' => 'vendor/composer/installed.json is absent',
            'repair' => 'composer install',
        ], $this->inspect());
    }

    public function testWithoutALockThereIsNothingToCompare(): void
    {
        self::assertSame(['status' => 'no_lock', 'reason' => 'composer.lock is absent'], $this->inspect());
    }

    public function testAConfiguredVendorDirIsRead(): void
    {
        file_put_contents($this->root . '/composer.json', json_encode(['config' => ['vendor-dir' => 'lib/deps']], JSON_THROW_ON_ERROR));
        mkdir($this->root . '/lib/deps/composer', 0o775, true);
        $this->lock([$this->package('acme/a', '1.0.0', 'aaa')]);
        $this->installed([$this->package('acme/a', '1.0.0', 'aaa')], true, 'lib/deps');

        self::assertSame(['status' => 'ok'], $this->inspect());
    }

    public function testAnUnsafeVendorDirIsNotInspected(): void
    {
        file_put_contents($this->root . '/composer.json', json_encode(['config' => ['vendor-dir' => '../elsewhere']], JSON_THROW_ON_ERROR));
        $this->lock([$this->package('acme/a', '1.0.0', 'aaa')]);

        self::assertSame([
            'status' => 'not_inspectable',
            'reason' => 'composer.json config.vendor-dir is not a plain relative path',
        ], $this->inspect());
    }

    public function testInvalidJsonIsNotInspectable(): void
    {
        $this->lock([$this->package('acme/a', '1.0.0', 'aaa')]);
        file_put_contents($this->root . '/vendor/composer/installed.json', '{');

        $result = $this->inspect();
        self::assertSame('not_inspectable', $result['status']);
        $reason = $result['reason'] ?? null;
        self::assertIsString($reason);
        self::assertStringStartsWith('installed.json is not valid JSON: ', $reason);
    }

    public function testAMalformedPackageEntryIsNotInspectable(): void
    {
        $this->lock([['name' => 'acme/a']]);
        $this->installed([]);

        self::assertSame([
            'status' => 'not_inspectable',
            'reason' => 'composer.lock packages has an entry without a name or version',
        ], $this->inspect());
    }

    public function testInstalledMetadataWithoutAnInstallModeIsNotInspectable(): void
    {
        $this->lock([$this->package('acme/a', '1.0.0', 'aaa')], [$this->package('acme/dev', '2.0.0', 'ddd')]);
        file_put_contents($this->root . '/vendor/composer/installed.json', json_encode([$this->package('acme/a', '1.0.0', 'aaa')], JSON_THROW_ON_ERROR));

        self::assertSame([
            'status' => 'not_inspectable',
            'reason' => 'vendor/composer/installed.json does not record whether dev packages were installed',
        ], $this->inspect());
    }

    public function testALockWithoutAPackagesListIsNotInspectable(): void
    {
        file_put_contents($this->root . '/composer.lock', json_encode(['packages-dev' => [$this->package('acme/dev', '2.0.0', 'ddd')]], JSON_THROW_ON_ERROR));
        $this->installed([]);

        self::assertSame(['status' => 'not_inspectable', 'reason' => 'composer.lock has no packages list'], $this->inspect());
    }

    public function testAnEmptyPackagesListIsValid(): void
    {
        $this->lock([]);
        $this->installed([]);

        self::assertSame(['status' => 'ok'], $this->inspect());
    }

    public function testANameThatIsNotVendorSlashNameIsNotInspectable(): void
    {
        $this->lock([$this->package('123', '1.0.0', 'aaa'), $this->package('456', '1.0.0', 'bbb')]);
        $this->installed([$this->package('123', '2.0.0', 'ccc'), $this->package('456', '2.0.0', 'ddd')]);

        self::assertSame([
            'status' => 'not_inspectable',
            'reason' => 'composer.lock packages has an entry whose name is not vendor/name',
        ], $this->inspect());
    }

    /** @return array<string, mixed> */
    private function inspect(): array
    {
        return (new DependencyLockInspector())->inspect($this->root);
    }

    /** @return array<string, mixed> */
    private function package(string $name, string $version, ?string $reference): array
    {
        $package = ['name' => $name, 'version' => $version];
        if ($reference !== null) {
            $package['source'] = ['type' => 'git', 'reference' => $reference];
        }

        return $package;
    }

    /**
     * @param list<array<string, mixed>> $packages
     * @param list<array<string, mixed>> $devPackages
     */
    private function lock(array $packages, array $devPackages = []): void
    {
        file_put_contents(
            $this->root . '/composer.lock',
            json_encode(['packages' => $packages, 'packages-dev' => $devPackages], JSON_THROW_ON_ERROR),
        );
    }

    /** @param list<array<string, mixed>> $packages */
    private function installed(array $packages, bool $dev = true, string $vendorDir = 'vendor'): void
    {
        file_put_contents(
            $this->root . '/' . $vendorDir . '/composer/installed.json',
            json_encode(['packages' => $packages, 'dev' => $dev, 'dev-package-names' => []], JSON_THROW_ON_ERROR),
        );
    }
}
