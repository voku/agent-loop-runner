<?php

declare(strict_types=1);

namespace voku\AgentLoopRunner\Tests\Unit\Application;

use PHPUnit\Framework\TestCase;

final class RunnerDoctorRolesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/runner-doctor-roles-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/.agent-loop-runner', 0777, true);
        $this->git(['init', '--quiet']);
        $this->git(['-c', 'user.name=X', '-c', 'user.email=x@y.test', 'commit', '--quiet', '--allow-empty', '-m', 'base']);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    /** @param list<string> $arguments */
    private function git(array $arguments): void
    {
        $process = proc_open(
            ['git', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            ['PATH' => (string) getenv('PATH')],
            ['bypass_shell' => true],
        );
        self::assertIsResource($process);
        stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $stderr);
    }

    private function removeDirectory(string $path): void
    {
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            $child = $path . '/' . $entry;
            if (is_link($child) || is_file($child)) {
                unlink($child);
            } elseif (is_dir($child)) {
                $this->removeDirectory($child);
            }
        }
        rmdir($path);
    }

    private function autoloadFile(): string
    {
        $loader = (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName();
        self::assertIsString($loader);

        return dirname($loader, 2) . '/autoload.php';
    }

    public function testRolesDistinguishAvailableAndMissingHosts(): void
    {
        $fake = $this->root . '/fake-claude';
        file_put_contents($fake, "#!/bin/sh\necho 'fake 1.0'\n");
        chmod($fake, 0755);
        file_put_contents($this->root . '/.agent-loop-runner/config.json', json_encode([
            'schema_version' => 1,
            'hosts' => [
                'claude' => ['binary' => $fake],
                'codex' => ['binary' => $this->root . '/missing-codex'],
            ],
            'roles' => ['builder' => 'codex', 'reviewer' => 'claude'],
        ], JSON_THROW_ON_ERROR));

        $process = proc_open(
            [
                PHP_BINARY,
                '-r',
                'require $argv[1]; spl_autoload_register(static function (string $c) use ($argv): void {'
                . ' $p = "voku\\\\AgentLoopRunner\\\\";'
                . ' if (str_starts_with($c, $p) && is_file($f = $argv[2] . "/" . str_replace("\\\\", "/", substr($c, strlen($p))) . ".php")) { require $f; }'
                . ' }); exit((new voku\AgentLoopRunner\Application\RunnerApplication(getcwd()))->run(["doctor"]));',
                $this->autoloadFile(),
                dirname(__DIR__, 3) . '/src',
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        $exit = proc_close($process);
        self::assertJson($stdout, 'stdout: ' . $stdout . ' stderr: ' . $stderr);

        $data = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame(0, $exit);
        self::assertSame('unavailable', $data['host_codex'] ?? null);
        $roles = $data['roles'] ?? null;
        self::assertIsArray($roles);
        self::assertSame('codex: unavailable', $roles['builder'] ?? null);
        self::assertSame('claude: available', $roles['reviewer'] ?? null);
        self::assertArrayHasKey('php', $data);
        self::assertArrayHasKey('execution_gateway', $data);
    }
}
