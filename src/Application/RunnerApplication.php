<?php

declare(strict_types=1);

namespace voku\AgentLoopRunner\Application;

use Composer\InstalledVersions;
use JsonException;
use RuntimeException;
use Throwable;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoopRunner\Config\RunnerConfig;
use voku\AgentLoopRunner\Execution\WaitingForAttention;
use voku\AgentLoop\Execution\ExecutionProjection;
use voku\AgentLoopRunner\Diagnostics\DependencyLockInspector;
use voku\AgentLoopRunner\Diagnostics\ValidationCommandInspector;
use voku\AgentLoopRunner\Git\GitCommand;
use voku\AgentLoopRunner\Host\AgyHostAdapter;
use voku\AgentLoopRunner\Host\ClaudeHostAdapter;
use voku\AgentLoopRunner\Host\CodexHostAdapter;
use voku\AgentLoopRunner\Host\HostAdapter;
use voku\AgentLoopRunner\Host\OpenCodeHostAdapter;
use voku\AgentLoopRunner\Process\EnvironmentProjector;
use voku\AgentLoopRunner\Process\ForegroundProcessSupervisor;
use voku\AgentLoopRunner\Workspace\GitWorktreeService;

final readonly class RunnerApplication
{
    public function __construct(private string $projectRoot)
    {
    }

    /** @param list<string> $arguments */
    public function run(array $arguments): int
    {
        $command = $arguments[0] ?? '';
        $task = $arguments[1] ?? null;
        if ($arguments === ['--version']) {
            echo 'agent-loop-runner ' . (InstalledVersions::getPrettyVersion('voku/agent-loop-runner') ?? 'unknown') . "\n";

            return ExitCode::OK;
        }
        try {
            return match ($command) {
                'doctor' => $this->doctor($task !== null && trim($task) !== '' ? $task : null),
                'status' => $this->withTask($task, fn (string $id): int => $this->status($id)),
                'run', 'resume' => $this->withTask($task, fn (string $id): int => $this->execute($id, $command, array_slice($arguments, 2))),
                'watch' => $this->withTask($task, fn (string $id): int => $this->watch($id, array_slice($arguments, 2))),
                'cancel' => $this->withTask($task, fn (string $id): int => $this->cancel($id)),
                'abandon' => $this->withTask($task, fn (string $id): int => $this->abandon($id, array_slice($arguments, 2))),
                'cleanup' => $this->withTask($task, fn (string $id): int => $this->cleanup($id)),
                'help', '--help' => $this->help(),
                default => $this->usage(),
            };
        } catch (Throwable $exception) {
            $message = $exception->getMessage();
            if ($message === 'No Contract exists for task ' . $task . '.') {
                $message .= ' The task needs an approved Contract first. Run: vendor/bin/agent-loop enter ' . $task;
            }
            fwrite(STDERR, $message . "\n");

            return $this->failureCode($exception);
        }
    }

    private function doctor(?string $taskId): int
    {
        $supervisor = new ForegroundProcessSupervisor();
        $config = RunnerConfig::load($this->projectRoot);
        $environment = (new EnvironmentProjector())->project($config->environmentAllowlist);
        $gitVersion = $this->gitVersion($supervisor);
        $gitProblem = $this->gitProblem($supervisor, $gitVersion);
        $checks = [
            'php' => PHP_VERSION,
            'git' => $gitVersion,
            'git_worktrees' => $gitProblem ?? 'available',
            'execution_gateway' => class_exists(ExecutionGateway::class) ? 'available' : 'missing',
        ];
        $hostAvailable = [];
        foreach ($this->hosts($config) as $id => $host) {
            $availability = $host->probe($supervisor, $this->projectRoot, $environment);
            $hostAvailable[$id] = $availability->available();
            $checks['host_' . $id] = $availability->available() ? ($availability->version ?? 'available') : 'unavailable';
        }
        $roles = [];
        foreach ($config->roles as $roleId => $hostId) {
            $roles[$roleId] = $hostId . ': ' . (($hostAvailable[$hostId] ?? false) ? 'available' : 'unavailable');
        }
        $checks['roles'] = $roles;
        $exit = $gitProblem !== null || in_array('missing', $checks, true) ? ExitCode::TRANSITION_REJECTED : ExitCode::OK;
        // Advisory only: a stale vendor/ is reported, never repaired, and never changes the exit code.
        $checks['dependencies'] = (new DependencyLockInspector())->inspect($this->projectRoot);
        if ($taskId !== null) {
            $checks['validation'] = $this->validationAdvisory($supervisor, $taskId);
        }
        $this->json($checks);

        return $exit;
    }

    /**
     * Read-only, advisory view of the current stage's declared validation commands.
     * Never submits a result, never writes, and never influences the exit code.
     *
     * @return array<string, mixed>
     */
    private function validationAdvisory(ForegroundProcessSupervisor $supervisor, string $taskId): array
    {
        $advisory = ['stage' => null, 'commands' => [], 'note' => ValidationCommandInspector::COMPLETENESS_NOTE];
        try {
            $gateway = new ExecutionGateway($this->projectRoot);
            $stageId = $gateway->projection($taskId)->currentStageId;
            if ($stageId === null) {
                $advisory['reason'] = 'no current stage';

                return $advisory;
            }
            $advisory['stage'] = $stageId;
            $bundle = $gateway->prepareStage($taskId, $stageId);
            $commands = $bundle->requiredValidation;
            $baseCommit = $bundle->baseCommit;
            if ($baseCommit === null) {
                $advisory['commands'] = ValidationCommandInspector::notInspectable($commands, 'Contract base commit is unknown');

                return $advisory;
            }
            $git = new GitCommand($supervisor, (new EnvironmentProjector())->project(['PATH']));
            $inspector = new ValidationCommandInspector(function (string $path) use ($git, $baseCommit): bool {
                $result = $git->run($this->projectRoot, ['ls-tree', '-r', '--name-only', $baseCommit, '--', $path]);
                if (!$result->successful()) {
                    throw new RuntimeException('git ls-tree failed');
                }

                return trim($result->stdout) !== '';
            });
            $advisory['commands'] = $inspector->inspect($commands);
        } catch (Throwable $exception) {
            $advisory['reason'] = 'validation commands could not be read: ' . $exception->getMessage();
        }

        return $advisory;
    }

    private function status(string $taskId): int
    {
        $this->json($this->controls()->status($taskId)->toArray());

        return ExitCode::OK;
    }

    /** @param list<string> $options */
    private function execute(string $taskId, string $command, array $options): int
    {
        $watch = in_array('--watch', $options, true);
        $watchCount = count(array_filter($options, static fn (string $option): bool => $option === '--watch'));
        if ((!$watch && $options !== []) || $watchCount > 1) {
            return $this->watchUsage();
        }
        $watchOptions = array_values(array_filter($options, static fn (string $option): bool => $option !== '--watch'));
        if ($watch && $this->parseWatchOptions($watchOptions) === null) {
            return $this->watchUsage();
        }
        $controls = $this->controls();
        try {
            $projection = $command === 'run' ? $controls->run($taskId) : $controls->resume($taskId);
        } catch (WaitingForAttention $exception) {
            if (!$watch) {
                throw $exception;
            }

            // Preserve the exact locked WAITING projection. The human might
            // have resolved this Attention before watch's first fresh read.
            return $this->watch($taskId, $watchOptions, $exception->projection);
        }
        $this->json([
            'task_id' => $projection->taskId,
            'complete' => $projection->complete(),
            'current_stage_id' => $projection->currentStageId,
        ]);

        return ExitCode::OK;
    }

    /**
     * Explicitly opt in to bounded foreground waits for current Attention.
     * Approval still belongs to Loop, and execution still goes through Runner.
     *
     * @param list<string> $options
     */
    private function watch(string $taskId, array $options, ?ExecutionProjection $waiting = null): int
    {
        $parsed = $this->parseWatchOptions($options);
        if ($parsed === null) {
            return $this->watchUsage();
        }

        $controls = $this->controls();
        $gateway = new ExecutionGateway($this->projectRoot);
        $watcher = new AttentionResumeWatcher(
            $gateway->projection(...),
            $controls->resumeExpected(...),
            static function (int $seconds): void {
                sleep($seconds);
            },
        );

        $projection = $watcher->watchAndResume(
            $taskId,
            $parsed['interval-seconds'] ?? 4,
            $parsed['timeout-seconds'] ?? 900,
            $waiting,
        );
        $this->json([
            'task_id' => $projection->taskId,
            'complete' => $projection->complete(),
            'current_stage_id' => $projection->currentStageId,
        ]);

        return ExitCode::OK;
    }

    /**
     * Watch options must be validated BEFORE any provider execution.
     *
     * @param list<string> $options
     * @return array<string, int>|null
     */
    private function parseWatchOptions(array $options): ?array
    {
        $parsed = [];
        foreach ($options as $option) {
            if (preg_match('/^--(interval-seconds|timeout-seconds)=([1-9][0-9]*)$/D', $option, $matches) !== 1
                || isset($parsed[$matches[1]])) {
                return null;
            }
            $number = (int) $matches[2];
            $limit = $matches[1] === 'interval-seconds' ? 60 : 86400;
            if ($number < 1 || $number > $limit) {
                return null;
            }
            $parsed[$matches[1]] = $number;
        }

        return $parsed;
    }

    private function watchUsage(): int
    {
        fwrite(STDERR, "Usage: agent-loop-runner watch TASK [--interval-seconds=1..60] [--timeout-seconds=1..86400]\nOr: agent-loop-runner <run|resume> TASK --watch [--interval-seconds=N] [--timeout-seconds=N]\n");

        return ExitCode::USAGE;
    }

    private function cancel(string $taskId): int
    {
        $this->controls()->cancel($taskId);

        return ExitCode::OK;
    }

    /** @param list<string> $options */
    private function abandon(string $taskId, array $options): int
    {
        $by = null;
        $reason = null;
        for ($i = 0, $count = count($options); $i < $count; $i += 2) {
            $value = $options[$i + 1] ?? null;
            if ($value === null || trim($value) === '') {
                return $this->abandonUsage();
            }
            if ($options[$i] === '--by') {
                $by = $value;
            } elseif ($options[$i] === '--reason') {
                $reason = $value;
            } else {
                return $this->abandonUsage();
            }
        }
        if ($by === null || $reason === null) {
            return $this->abandonUsage();
        }

        $attempt = $this->controls()->abandon($taskId, $by, $reason);
        $this->json([
            'task_id' => $attempt->taskId,
            'stage_id' => $attempt->stageId,
            'attempt' => $attempt->attempt,
            'status' => $attempt->status->value,
            'abandoned_by' => $attempt->process['abandoned_by'] ?? null,
            'abandoned_reason' => $attempt->process['abandoned_reason'] ?? null,
            'abandoned_at' => $attempt->process['abandoned_at'] ?? null,
        ]);

        return ExitCode::OK;
    }

    private function abandonUsage(): int
    {
        fwrite(STDERR, "Usage: agent-loop-runner abandon TASK --by <actor> --reason <text>\n");

        return ExitCode::USAGE;
    }

    private function cleanup(string $taskId): int
    {
        $this->controls()->cleanup($taskId);

        return ExitCode::OK;
    }

    private function controls(): RunnerControlService
    {
        return new RunnerControlService($this->projectRoot);
    }

    /** @return array<string, HostAdapter> */
    private function hosts(RunnerConfig $config): array
    {
        return [
            'codex' => new CodexHostAdapter($config->binary('codex'), resourceCommand: $config->resourceCommandForHost('codex')),
            'claude' => new ClaudeHostAdapter($config->binary('claude'), resourceCommand: $config->resourceCommandForHost('claude')),
            'opencode' => new OpenCodeHostAdapter($config->binary('opencode'), resourceCommand: $config->resourceCommandForHost('opencode')),
            'agy' => new AgyHostAdapter($config->binary('agy'), resourceCommand: $config->resourceCommandForHost('agy')),
        ];
    }

    private function gitVersion(ForegroundProcessSupervisor $supervisor): string
    {
        try {
            $result = (new GitCommand($supervisor, (new EnvironmentProjector())->project(['PATH'])))
                ->run($this->projectRoot, ['--version']);
        } catch (RuntimeException) {
            // Without setsid the supervisor starts Git itself and throws if there is none.
            return 'unavailable';
        }

        return $result->successful() ? trim($result->stdout) : 'unavailable';
    }

    /** What keeps Git from making a worktree of this project, with the next step, or null. */
    private function gitProblem(ForegroundProcessSupervisor $supervisor, string $gitVersion): ?string
    {
        if ($gitVersion === 'unavailable') {
            return 'The git program is missing or does not start. Install Git and make sure that it is in PATH.';
        }
        $git = new GitCommand($supervisor, (new EnvironmentProjector())->project(['PATH', 'HOME']));
        $repository = $git->run($this->projectRoot, ['rev-parse', '--show-toplevel']);
        if (!$repository->successful()) {
            return 'Git finds no usable repository here (' . strtok(trim($repository->stderr), "\n")
                . '). Go to the root of your project, or run "git init" there and make a first commit.';
        }
        try {
            (new GitWorktreeService($git))->assertRepository($this->projectRoot);
        } catch (RuntimeException) {
            return 'This directory is not the root of its Git worktree. Go to ' . trim($repository->stdout) . ' and run the command there.';
        }
        if (!$git->run($this->projectRoot, ['rev-parse', '--verify', '--quiet', 'HEAD'])->successful()) {
            return 'The Git repository has no commit. Make a first commit with "git add <files>" and "git commit".';
        }

        return null;
    }

    /** @param callable(string): int $callback */
    private function withTask(?string $taskId, callable $callback): int
    {
        if ($taskId === null || trim($taskId) === '') {
            return $this->usage();
        }

        return $callback($taskId);
    }

    private function help(): int
    {
        echo <<<'HELP'
            Usage: agent-loop-runner <command> [TASK]

            Commands:
              doctor [TASK]   Check PHP, Git and the coding hosts
              status TASK     Show the current stage and its attempt
              run TASK        Run the authorized stage in its own Git worktree
              resume TASK     Continue an interrupted run
              watch TASK      Wait for an open decision, then continue
              cancel TASK     Stop the active process
              abandon TASK --by <actor> --reason <text>
                              Give up an attempt whose process is gone
              cleanup TASK    Remove the worktree after the run is complete
              help            Show this list
              --version       Print the installed version

            Options: see "CLI Reference" in the README.

            HELP;

        return ExitCode::OK;
    }

    private function usage(): int
    {
        fwrite(STDERR, "Usage: agent-loop-runner <doctor|status|run|resume|watch|cancel|abandon|cleanup> [TASK]\n");

        return ExitCode::USAGE;
    }

    /** @param array<string, mixed> $value */
    private function json(array $value): void
    {
        try {
            $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new RuntimeException('Unable to encode command output.', 0, $exception);
        }
        fwrite(STDOUT, $json . "\n");
    }

    /**
     * The code word is the start of the message of the failure, or of an error that it wraps. Anywhere else a message
     * holds paths, task ids, artifact references and quoted errors, which say nothing about the kind of failure.
     */
    private function failureCode(Throwable $failure): int
    {
        for ($error = $failure; $error !== null; $error = $error->getPrevious()) {
            foreach ([
                'HOST_UNAVAILABLE' => ExitCode::HOST_UNAVAILABLE,
                'QUOTA_LIMIT_REACHED' => ExitCode::HOST_UNAVAILABLE,
                'PROCESS_TIMEOUT' => ExitCode::PROCESS_TIMEOUT,
                'PROCESS_FAILED' => ExitCode::PROCESS_FAILED,
                'INVALID_STAGE_RESULT' => ExitCode::INVALID_STAGE_RESULT,
                'STALE_[A-Z_]+' => ExitCode::STALE_STATE,
                'TRANSITION_REJECTED' => ExitCode::TRANSITION_REJECTED,
                'WAITING_FOR_ATTENTION' => ExitCode::WAITING_FOR_ATTENTION,
                'WATCH_LIMIT' => ExitCode::WAITING_FOR_ATTENTION,
                'WATCH_TIMEOUT' => ExitCode::WATCH_TIMEOUT,
                'PROCESS_CANCELLED' => ExitCode::PROCESS_CANCELLED,
            ] as $word => $code) {
                if (preg_match('/\A' . $word . ': /', $error->getMessage()) === 1) {
                    return $code;
                }
            }
        }

        return ExitCode::INTERNAL;
    }
}
