<?php

declare(strict_types=1);

namespace voku\AgentLoopRunner\Tests\Integration\Application;

use Composer\InstalledVersions;
use PHPUnit\Framework\TestCase;
use voku\AgentLoopRunner\Application\ExitCode;

/** What the command says to somebody who has just installed it. */
final class FirstUseTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/runner-first-use-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->root));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testDoctorFailsWithoutTheGitProgram(): void
    {
        $this->git('init -q');
        $this->git('-c user.name=X -c user.email=x@y.test commit -q --allow-empty -m base');

        $this->assertDoctorFails('Install Git', ['PATH' => $this->root]);
    }

    public function testDoctorFailsOutsideAGitRepository(): void
    {
        $this->assertDoctorFails('git init');
    }

    public function testDoctorFailsInARepositoryWithoutACommit(): void
    {
        $this->git('init -q');

        $this->assertDoctorFails('Make a first commit');
    }

    public function testATaskWithoutAContractNamesTheNextCommand(): void
    {
        [$exit, $stdout, $stderr] = $this->runner(['run', 'TASK-1']);

        self::assertSame(ExitCode::INTERNAL, $exit);
        self::assertSame('', $stdout);
        self::assertSame(
            "No Contract exists for task TASK-1. The task needs an approved Contract first. Run: vendor/bin/agent-loop enter TASK-1\n",
            $stderr,
        );
    }

    public function testHelpPrintsEveryCommandToStdout(): void
    {
        [$exit, $stdout, $stderr] = $this->runner(['--help']);

        self::assertSame(ExitCode::OK, $exit);
        self::assertSame('', $stderr);
        foreach (['doctor', 'status', 'run', 'resume', 'watch', 'cancel', 'abandon', 'cleanup'] as $command) {
            self::assertStringContainsString("\n  " . $command . ' ', $stdout);
        }
        self::assertSame([$exit, $stdout, $stderr], $this->runner(['help']));
    }

    public function testVersionPrintsTheInstalledPackageVersion(): void
    {
        $version = InstalledVersions::getPrettyVersion('voku/agent-loop-runner');
        self::assertIsString($version);

        self::assertSame([ExitCode::OK, 'agent-loop-runner ' . $version . "\n", ''], $this->runner(['--version']));
    }

    /** @param array<string, string> $environment */
    private function assertDoctorFails(string $nextStep, array $environment = []): void
    {
        [$exit, $stdout] = $this->runner(['doctor'], $environment);

        self::assertSame(ExitCode::TRANSITION_REJECTED, $exit);
        $data = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        $line = $data['git_worktrees'] ?? null;
        self::assertIsString($line);
        self::assertStringContainsString($nextStep, $line);
        self::assertStringNotContainsString("\n", $line);
    }

    private function git(string $arguments): void
    {
        exec('git -C ' . escapeshellarg($this->root) . ' ' . $arguments, $output, $exit);
        self::assertSame(0, $exit);
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     * @return array{int, string, string}
     */
    private function runner(array $arguments, array $environment = []): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/bin/agent-loop-runner', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            array_replace(getenv(), $environment),
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }
}
