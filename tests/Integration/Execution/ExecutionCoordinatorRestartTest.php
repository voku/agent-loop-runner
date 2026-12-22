<?php

declare(strict_types=1);

namespace voku\AgentLoopRunner\Tests\Integration\Execution;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Execution\AttentionKind;
use voku\AgentLoop\Execution\AttentionRequest;
use voku\AgentLoop\Execution\ExecutionEnvironmentObservation;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionProjection;
use voku\AgentLoop\Execution\ExecutionStageKind;
use voku\AgentLoop\Execution\StageArtifactObservation;
use voku\AgentLoop\Execution\StageCandidateObservation;
use voku\AgentLoop\Execution\StageExecutionBundle;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Execution\StageResult;
use voku\AgentLoopRunner\Application\RunnerControlService;
use voku\AgentLoopRunner\Config\RunnerConfig;
use voku\AgentLoopRunner\Diagnostics\DiagnosticLogStore;
use voku\AgentLoopRunner\Execution\CompletionEnvelopeParser;
use voku\AgentLoopRunner\Execution\CoordinatorHook;
use voku\AgentLoopRunner\Execution\ExecutionCoordinator;
use voku\AgentLoopRunner\Execution\ExecutionGatewayPort;
use voku\AgentLoopRunner\Execution\InvalidCompletionEnvelope;
use voku\AgentLoopRunner\Execution\NullCoordinatorHook;
use voku\AgentLoopRunner\Execution\WaitingForAttention;
use voku\AgentLoopRunner\Git\GitCommand;
use voku\AgentLoopRunner\Host\HostAdapter;
use voku\AgentLoopRunner\Host\HostAvailability;
use voku\AgentLoopRunner\Host\HostExecutionRequest;
use voku\AgentLoopRunner\Host\HostExecutionResult;
use voku\AgentLoopRunner\Process\ForegroundProcessSupervisor;
use voku\AgentLoopRunner\Process\ProcessResult;
use voku\AgentLoopRunner\Process\ProcessSupervisor;
use voku\AgentLoopRunner\RunnerLayout;
use voku\AgentLoopRunner\Runtime\AttemptStatus;
use voku\AgentLoopRunner\Runtime\RunExecutionLock;
use voku\AgentLoopRunner\Runtime\RuntimeJournal;
use voku\AgentLoopRunner\Workspace\GitWorktreeService;
use voku\AgentLoopRunner\Workspace\RunWorkspaceManager;
use voku\AgentLoopRunner\Workspace\WorkspaceCandidateHasher;

final class ExecutionCoordinatorRestartTest extends TestCase
{
    private string $root;
    private string $base;
    private RuntimeJournal $journal;
    private RunWorkspaceManager $workspaces;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/runner-coordinate-' . bin2hex(random_bytes(5));
        mkdir($this->root);
        $this->git(['init', '-q']);
        $this->git(['config', 'user.email', 'x@y.test']);
        $this->git(['config', 'user.name', 'X']);
        file_put_contents($this->root . '/file.txt', 'base');
        $this->git(['add', '.']);
        $this->git(['commit', '-qm', 'base']);
        $this->base = trim($this->git(['rev-parse', 'HEAD']));
        $layout = new RunnerLayout($this->root);
        $command = new GitCommand(new ForegroundProcessSupervisor(), ['PATH' => (string) getenv('PATH')]);
        $this->journal = new RuntimeJournal($layout);
        $this->workspaces = new RunWorkspaceManager($layout, new GitWorktreeService($command), new WorkspaceCandidateHasher($command));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** @return iterable<string, array{non-empty-string}> */
    public static function recoverableBoundaries(): iterable
    {
        yield 'process exited' => ['after_process_exit'];
        yield 'candidate observed' => ['after_candidate_observation'];
        yield 'evidence registered' => ['after_evidence_registration'];
        yield 'result persisted' => ['after_result_persisted'];
        yield 'Loop accepted' => ['after_submission_accepted'];
        yield 'Runner reconciled' => ['after_reconciled_accepted'];
    }

    #[DataProvider('recoverableBoundaries')]
    public function testReviewObservationsSurviveACrashAtEveryDurableBoundary(string $boundary): void
    {
        $gateway = new FakeGateway($this->root, $this->base);
        $host = new MutatingCountingHost(observations: ['known limit: Windows paths are untested']);
        try {
            $this->coordinator($gateway, $host, new ThrowAtBoundary($boundary))->run('TASK');
            self::fail('Expected injected crash.');
        } catch (InjectedCrash) {
        }

        self::assertTrue($this->coordinator($gateway, $host, new NullCoordinatorHook())->resume('TASK')->complete());
        self::assertSame(1, $host->executions);
        self::assertSame(1, $gateway->submissions);
        self::assertSame(['known limit: Windows paths are untested'], $gateway->lastObservations, 'The observation must reach Loop from the journal, not only from the live process output.');
    }

    public function testLegacyMarkerWithoutObservationsSubmitsNone(): void
    {
        $gateway = new FakeGateway($this->root, $this->base);
        self::assertTrue($this->coordinator($gateway, new MutatingCountingHost(), new NullCoordinatorHook())->run('TASK')->complete());
        self::assertSame([], $gateway->lastObservations);
    }

    #[DataProvider('recoverableBoundaries')]
    public function testCrashAfterDurableBoundaryNeverExecutesHostTwice(string $boundary): void
    {
        $gateway = new FakeGateway($this->root, $this->base);
        $host = new MutatingCountingHost();
        try {
            $this->coordinator($gateway, $host, new ThrowAtBoundary($boundary))->run('TASK');
            self::fail('Expected injected crash.');
        } catch (InjectedCrash) {
        }

        self::assertSame(1, $host->executions);
        $complete = $this->coordinator($gateway, $host, new NullCoordinatorHook())->resume('TASK');
        self::assertTrue($complete->complete());
        self::assertSame(1, $host->executions, 'Restart after a durable post-process boundary must not execute the host again.');
        self::assertSame(1, $gateway->submissions);
    }

    public function testCrashBeforeProcessReusesStableSubmissionAndReobservesCurrentEnvironment(): void
    {
        $gateway = new FakeGateway($this->root, $this->base);
        $host = new MutatingCountingHost();
        try {
            $this->coordinator($gateway, $host, new ThrowAtBoundary('before_process_start'))->run('TASK');
            self::fail('Expected injected crash.');
        } catch (InjectedCrash) {
        }
        $submission = $this->journal->load('TASK')?->submissionId;
        self::assertSame(1, $host->probes);
        $host->version = '2';

        $this->coordinator($gateway, $host, new NullCoordinatorHook())->resume('TASK');
        self::assertSame(1, $host->executions);
        self::assertSame(2, $host->probes);
        self::assertSame(2, $gateway->environmentPreparations);
        self::assertSame('2', $gateway->lastEnvironmentObservation?->tools[0]->version);
        self::assertSame($submission, $gateway->lastSubmissionId);
    }

    public function testPersistedContextIdentitySurvivesRestartWithoutSecondExecution(): void
    {
        $gateway = new FakeGateway($this->root, $this->base);
        $host = new MutatingCountingHost();

        try {
            $this->coordinator($gateway, $host, new ThrowAtBoundary('after_result_persisted'))->run('TASK');
            self::fail('Expected injected crash after result persistence.');
        } catch (InjectedCrash) {
        }

        $persisted = $this->journal->load('TASK');
        self::assertNotNull($persisted);
        self::assertIsArray($persisted->stageResult);
        $contextId = $persisted->stageResult['context_id'] ?? null;
        self::assertIsString($contextId);
        self::assertStringStartsWith('runner-context:sha256:', $contextId);
        self::assertSame(1, $host->executions);

        $complete = $this->coordinator($gateway, $host, new NullCoordinatorHook())->resume('TASK');
        self::assertTrue($complete->complete());
        self::assertSame(1, $host->executions);
        self::assertSame($contextId, $gateway->lastContextId);
    }

    public function testEnvironmentObservationDoesNotCopyAllowlistedSecretValuesIntoPromptFacts(): void
    {
        $previous = getenv('OPENAI_API_KEY');
        putenv('OPENAI_API_KEY=runner-secret-must-not-enter-observation');
        try {
            $gateway = new FakeGateway($this->root, $this->base);
            $host = new MutatingCountingHost();
            $this->coordinator($gateway, $host, new NullCoordinatorHook())->run('TASK');

            self::assertSame(1, $host->probes);
            self::assertSame(1, $gateway->environmentPreparations);
            self::assertNotNull($gateway->lastEnvironmentObservation);
            self::assertSame('codex', $gateway->lastEnvironmentObservation->hostId);
            self::assertSame('codex', $gateway->lastEnvironmentObservation->tools[0]->id);
            self::assertStringNotContainsString(
                'runner-secret-must-not-enter-observation',
                json_encode($gateway->lastEnvironmentObservation->toArray(), JSON_THROW_ON_ERROR),
            );
            self::assertStringContainsString('environment-bound:', $host->lastPrompt ?? '');
        } finally {
            $previous === false ? putenv('OPENAI_API_KEY') : putenv('OPENAI_API_KEY=' . $previous);
        }
    }

    public function testUnavailableSelectedHostFailsBeforeEnvironmentPromptOrExecution(): void
    {
        $gateway = new FakeGateway($this->root, $this->base);
        $host = new MutatingCountingHost(available: false);

        try {
            $this->coordinator($gateway, $host, new NullCoordinatorHook())->run('TASK');
            self::fail('Expected unavailable host rejection.');
        } catch (RuntimeException $exception) {
            self::assertSame('HOST_UNAVAILABLE: codex', $exception->getMessage());
        }

        self::assertSame(1, $host->probes);
        self::assertSame(0, $host->executions);
        self::assertSame(0, $gateway->environmentPreparations);
    }

    public function testCancellationDuringProviderExecutionIsReportedAndNeverAccepted(): void
    {
        $gateway = new FakeGateway($this->root, $this->base);
        $host = new CancellingHost($this->journal);

        try {
            $this->coordinator($gateway, $host, new NullCoordinatorHook())->run('TASK');
            self::fail('Expected cancelled provider attempt.');
        } catch (RuntimeException $exception) {
            self::assertSame('PROCESS_CANCELLED: provider attempt was cancelled while it was running.', $exception->getMessage());
        }

        self::assertSame(1, $host->executions);
        self::assertSame(0, $gateway->submissions);
        self::assertSame(0, $gateway->candidateRegistrations);
        self::assertSame(AttemptStatus::Cancelled, $this->journal->load('TASK')?->status);
    }

    public function testCancellationAfterInitialCheckIsReportedBeforeContextEvidence(): void
    {
        $gateway = new FakeGateway($this->root, $this->base);
        $hook = new class($this->journal) implements CoordinatorHook {
            public function __construct(private readonly RuntimeJournal $journal) {}

            public function reached(string $boundary): void
            {
                if ($boundary === 'after_cancellation_check') {
                    $attempt = $this->journal->load('TASK');
                    if ($attempt === null) {
                        throw new RuntimeException('Expected a journaled provider attempt.');
                    }
                    $this->journal->cancel($attempt, static fn (): bool => true);
                }
            }
        };

        try {
            $this->coordinator($gateway, new MutatingCountingHost(), $hook)->run('TASK');
            self::fail('Expected cancelled provider attempt.');
        } catch (RuntimeException $exception) {
            self::assertStringStartsWith('PROCESS_CANCELLED:', $exception->getMessage());
        }
        self::assertSame(0, $gateway->submissions);
        self::assertSame(0, $gateway->candidateRegistrations);
        self::assertSame(AttemptStatus::Cancelled, $this->journal->load('TASK')?->status);
    }

    public function testCrashAfterProcessStartFailsClosedWithoutSecondHostExecution(): void
    {
        $gateway = new FakeGateway($this->root, $this->base);
        $startingHost = new StartThenCrashHost();
        try {
            $this->coordinator($gateway, $startingHost, new NullCoordinatorHook())->run('TASK');
            self::fail('Expected injected crash after process start observation.');
        } catch (InjectedCrash) {
        }
        self::assertSame(AttemptStatus::ProcessStarted, $this->journal->load('TASK')?->status);

        $replacementHost = new MutatingCountingHost();
        try {
            $this->coordinator($gateway, $replacementHost, new NullCoordinatorHook())->resume('TASK');
            self::fail('Expected fail-closed unresolved process observation.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('incomplete prior process observation', $exception->getMessage());
        }
        self::assertSame(0, $replacementHost->executions);
    }

    public function testRefusedMarkerKeepsTheProcessExitAndCleanupFreesTheTask(): void
    {
        $gateway = new FakeGateway($this->root, $this->base);
        try {
            $this->coordinator($gateway, new MarkerlessHost(), new NullCoordinatorHook())->run('TASK');
            self::fail('Expected a refused completion marker.');
        } catch (InvalidCompletionEnvelope $exception) {
            self::assertStringStartsWith('INVALID_STAGE_RESULT:', $exception->getMessage());
        }
        $attempt = $this->journal->load('TASK');
        self::assertNotNull($attempt);
        self::assertSame(AttemptStatus::ProcessExited, $attempt->status);
        self::assertNull($attempt->completionEnvelope);
        self::assertSame(0, $attempt->process['exit_code'] ?? null);
        self::assertSame(0, $gateway->submissions);

        $host = new MutatingCountingHost();
        try {
            $this->coordinator($gateway, $host, new NullCoordinatorHook())->resume('TASK');
            self::fail('Expected the refused attempt to stay closed until cleanup.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('agent-loop-runner cleanup TASK', $exception->getMessage());
        }
        self::assertSame(0, $host->executions);

        (new RunnerControlService($this->root))->cleanup('TASK');
        $this->coordinator($gateway, $host, new NullCoordinatorHook())->run('TASK');
        self::assertSame(1, $host->executions);
        self::assertSame(1, $gateway->submissions);
    }

    public function testConcurrentRunnerForSameTaskFailsBeforeSecondHostExecution(): void
    {
        $lock = RunExecutionLock::acquire(new RunnerLayout($this->root), 'TASK');
        $gateway = new FakeGateway($this->root, $this->base);
        $host = new MutatingCountingHost();
        try {
            $this->coordinator($gateway, $host, new NullCoordinatorHook())->run('TASK');
            self::fail('Expected same-task execution lock rejection.');
        } catch (RuntimeException $exception) {
            self::assertStringStartsWith('STALE_RUN: another Runner process', $exception->getMessage());
            self::assertSame(0, $host->executions);
        } finally {
            $lock->release();
        }
    }

    public function testWaitingExceptionCarriesExactLockedAttentionSnapshot(): void
    {
        $gateway = new FakeGateway($this->root, $this->base);
        $gateway->attention = new AttentionRequest(
            'attention-1', 'TASK', 'RUN', AttentionKind::APPROVAL_REQUIRED,
            'Human decision needed', 'builder', '2026-11-11T12:00:00Z',
        );
        $host = new MutatingCountingHost();
        try {
            $this->coordinator($gateway, $host, new NullCoordinatorHook())->run('TASK');
            self::fail('A pending owner Attention must interrupt execution.');
        } catch (WaitingForAttention $exception) {
            self::assertSame('attention-1', $exception->projection->attention?->id);
            self::assertSame('RUN', $exception->projection->runId);
            self::assertSame('builder', $exception->projection->currentStageId);
        }
        self::assertSame(0, $host->executions);
        self::assertNull($this->journal->load('TASK'));
    }

    public function testResumeExpectedRejectsChangedRunStageAndAttemptUnderLock(): void
    {
        $gateway = new FakeGateway($this->root, $this->base);
        $host = new MutatingCountingHost();
        $current = $gateway->projection('TASK');

        foreach (['run', 'stage', 'attempt', 'candidate'] as $drift) {
            $expected = new ExecutionProjection(
                $current->taskId,
                $drift === 'run' ? 'old-run' : $current->runId,
                $current->contractRevision,
                $current->profile,
                $current->executionPlanDigest,
                $drift === 'stage' ? 'old-stage' : $current->currentStageId,
                $drift === 'attempt' ? 99 : $current->currentAttempt,
                null,
                $current->handoffs,
                $drift === 'candidate' ? 'old-candidate' : $current->candidateRevision,
            );

            try {
                $this->coordinator($gateway, $host, new NullCoordinatorHook())->resumeExpected('TASK', $expected);
                self::fail('Expected stale locked owner binding for ' . $drift);
            } catch (RuntimeException $exception) {
                self::assertStringStartsWith('STALE_RUN: watched owner binding', $exception->getMessage());
            }
            self::assertSame(0, $host->executions, 'No host may start for ' . $drift);
            self::assertSame(0, $host->probes, 'Host availability must not be probed for ' . $drift);
            self::assertNull($this->journal->load('TASK'));
        }
    }

    public function testResumeExpectedWithExactOwnerBindingCanExecute(): void
    {
        $gateway = new FakeGateway($this->root, $this->base);
        $host = new MutatingCountingHost();

        $result = $this->coordinator($gateway, $host, new NullCoordinatorHook())
            ->resumeExpected('TASK', $gateway->projection('TASK'));

        self::assertTrue($result->complete());
        self::assertSame(1, $host->executions);
    }

    private function coordinator(FakeGateway $gateway, HostAdapter $host, CoordinatorHook $hook): ExecutionCoordinator
    {
        return new ExecutionCoordinator(
            $gateway,
            $this->journal,
            $this->workspaces,
            new CompletionEnvelopeParser(),
            RunnerConfig::defaults(),
            ['codex' => $host],
            new ForegroundProcessSupervisor(),
            new DiagnosticLogStore(new RunnerLayout($this->root)),
            $hook,
        );
    }

    /** @param list<string> $args */
    private function git(array $args): string
    {
        $process = proc_open(['git', '-C', $this->root, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), (string) $stderr);

        return (string) $stdout;
    }
}

final class FakeGateway implements ExecutionGatewayPort
{
    public bool $complete = false;
    public int $submissions = 0;

    /** @var list<non-empty-string> */
    public array $lastObservations = [];
    public int $candidateRegistrations = 0;
    public int $artifactRegistrations = 0;
    public int $environmentPreparations = 0;
    public ?string $lastSubmissionId = null;
    public ?string $lastContextId = null;
    public ?ExecutionEnvironmentObservation $lastEnvironmentObservation = null;
    public ?AttentionRequest $attention = null;

    public function __construct(private readonly string $root, private readonly string $base)
    {
    }

    public function projection(string $taskId): ExecutionProjection
    {
        return new ExecutionProjection(
            $taskId,
            'RUN',
            1,
            ExecutionProfileName::SURGICAL,
            'sha256:' . str_repeat('a', 64),
            $this->complete ? null : 'builder',
            1,
            $this->attention,
            [],
            $this->base,
        );
    }

    public function prepareStage(string $taskId, string $stageId): StageExecutionBundle
    {
        return new StageExecutionBundle(
            $taskId,
            'RUN',
            1,
            'sha256:' . str_repeat('a', 64),
            $stageId,
            1,
            ExecutionStageKind::AGENT,
            'builder',
            true,
            $this->root,
            $this->base,
            $this->base,
            ['path' => 'contract', 'sha256' => 'sha256:' . str_repeat('b', 64)],
            null,
            ['src'],
            ['test'],
            null,
            [StageOutcome::PASS, StageOutcome::FAILED],
            'AGENT_LOOP_STAGE_RESULT ',
            "do work\n",
            contextIdRequired: true,
        );
    }

    public function prepareStageForEnvironment(
        string $taskId,
        string $stageId,
        ExecutionEnvironmentObservation $observation,
    ): StageExecutionBundle {
        ++$this->environmentPreparations;
        $this->lastEnvironmentObservation = $observation;
        $bundle = $this->prepareStage($taskId, $stageId);

        return new StageExecutionBundle(
            taskId: $bundle->taskId,
            runId: $bundle->runId,
            contractRevision: $bundle->contractRevision,
            executionPlanDigest: $bundle->executionPlanDigest,
            stageId: $bundle->stageId,
            attempt: $bundle->attempt,
            kind: $bundle->kind,
            roleId: $bundle->roleId,
            mayMutate: $bundle->mayMutate,
            repositoryRoot: $bundle->repositoryRoot,
            baseCommit: $bundle->baseCommit,
            candidateRevision: $bundle->candidateRevision,
            contractSource: $bundle->contractSource,
            recallSource: $bundle->recallSource,
            allowedScope: $bundle->allowedScope,
            requiredValidation: $bundle->requiredValidation,
            priorHandoff: $bundle->priorHandoff,
            acceptedOutcomes: $bundle->acceptedOutcomes,
            completionMarker: $bundle->completionMarker,
            prompt: 'environment-bound:' . $observation->digest() . "\n",
            environmentObservationDigest: $observation->digest(),
            contextPolicy: $bundle->contextPolicy,
            contextIdRequired: $bundle->contextIdRequired,
        );
    }

    public function recordStageCandidate(StageCandidateObservation $observation): string
    {
        ++$this->candidateRegistrations;

        return 'execution-evidence:sha256:' . hash('sha256', $observation->candidateRevision);
    }

    public function recordStageArtifact(StageArtifactObservation $observation): string
    {
        ++$this->artifactRegistrations;

        return 'execution-evidence:sha256:' . hash('sha256', $observation->sourceReference . "\0" . $observation->sourceDigest);
    }

    public function submitStageResult(StageResult $result): ExecutionProjection
    {
        ++$this->submissions;
        $this->lastSubmissionId = $result->submissionId;
        $this->lastContextId = $result->contextId;
        $this->lastObservations = $result->observations;
        $this->complete = true;

        return $this->projection($result->taskId);
    }

    public function runDeterministicStage(string $taskId, string $stageId, ?string $candidateWorkspace = null): ExecutionProjection
    {
        throw new RuntimeException('not expected');
    }
}

final class MutatingCountingHost implements HostAdapter
{
    public int $executions = 0;
    public int $probes = 0;
    public string $version = '1';
    public ?string $lastPrompt = null;

    /** @param list<non-empty-string> $observations reported in the completion marker when non-empty */
    public function __construct(private readonly bool $available = true, private readonly array $observations = [])
    {
    }

    public function id(): string
    {
        return 'codex';
    }

    public function probe(ProcessSupervisor $processSupervisor, string $workingDirectory, array $environment): HostAvailability
    {
        ++$this->probes;

        return $this->available
            ? new HostAvailability('codex', 'fake', $this->version, null)
            : new HostAvailability('codex', null, null, 'binary not found');
    }

    public function execute(HostExecutionRequest $request, ProcessSupervisor $processSupervisor): HostExecutionResult
    {
        ++$this->executions;
        $this->lastPrompt = $request->prompt;
        file_put_contents($request->workingDirectory . '/candidate.txt', 'candidate');
        file_put_contents($request->workingDirectory . '/artifact.txt', 'artifact');
        $startedAt = '2026-01-01T00:00:00+00:00';
        $request->observer->started(10_000 + $this->executions, $startedAt);

        return new HostExecutionResult(
            'codex',
            new ProcessResult(
                0,
                $this->observations === []
                    ? "AGENT_LOOP_STAGE_RESULT {\"outcome\":\"pass\",\"summary\":\"done\",\"artifact_references\":[\"artifact.txt\"],\"validation_references\":[]}\n"
                    : 'AGENT_LOOP_STAGE_RESULT ' . json_encode([
                        'outcome' => 'pass',
                        'summary' => 'done',
                        'artifact_references' => ['artifact.txt'],
                        'validation_references' => [],
                        'observations' => $this->observations,
                    ], JSON_THROW_ON_ERROR) . "\n",
                '',
                false,
                $startedAt,
                '2026-01-01T00:00:01+00:00',
            ),
        );
    }
}

final class CancellingHost implements HostAdapter
{
    public int $executions = 0;

    public function __construct(private readonly RuntimeJournal $journal)
    {
    }

    public function id(): string
    {
        return 'codex';
    }

    public function probe(ProcessSupervisor $processSupervisor, string $workingDirectory, array $environment): HostAvailability
    {
        return new HostAvailability('codex', 'fake', '1', null);
    }

    public function execute(HostExecutionRequest $request, ProcessSupervisor $processSupervisor): HostExecutionResult
    {
        ++$this->executions;
        $startedAt = '2026-01-01T00:00:00+00:00';
        $request->observer->started(20_000, $startedAt);
        $attempt = $this->journal->load('TASK');
        if ($attempt === null) {
            throw new RuntimeException('Expected a journaled provider attempt.');
        }
        $this->journal->cancel($attempt, static fn (): bool => true);

        return new HostExecutionResult(
            'codex',
            new ProcessResult(
                0,
                "AGENT_LOOP_STAGE_RESULT {\"outcome\":\"pass\",\"summary\":\"cancelled output\",\"artifact_references\":[],\"validation_references\":[]}\n",
                '',
                false,
                $startedAt,
                '2026-01-01T00:00:01+00:00',
            ),
        );
    }
}

final class MarkerlessHost implements HostAdapter
{
    public function id(): string
    {
        return 'codex';
    }

    public function probe(ProcessSupervisor $processSupervisor, string $workingDirectory, array $environment): HostAvailability
    {
        return new HostAvailability('codex', 'fake', '1', null);
    }

    public function execute(HostExecutionRequest $request, ProcessSupervisor $processSupervisor): HostExecutionResult
    {
        $startedAt = '2026-01-01T00:00:00+00:00';
        $request->observer->started(30_000, $startedAt);

        return new HostExecutionResult(
            'codex',
            new ProcessResult(0, "Done, but without a completion marker.\n", '', false, $startedAt, '2026-01-01T00:00:01+00:00'),
        );
    }
}

final class StartThenCrashHost implements HostAdapter
{
    public function id(): string
    {
        return 'codex';
    }

    public function probe(ProcessSupervisor $processSupervisor, string $workingDirectory, array $environment): HostAvailability
    {
        return new HostAvailability('codex', 'fake', '1', null);
    }

    public function execute(HostExecutionRequest $request, ProcessSupervisor $processSupervisor): HostExecutionResult
    {
        $request->observer->started(999_999, '2026-01-01T00:00:00+00:00');
        throw new InjectedCrash();
    }
}

final readonly class ThrowAtBoundary implements CoordinatorHook
{
    public function __construct(private string $boundary)
    {
    }

    public function reached(string $boundary): void
    {
        if ($boundary === $this->boundary) {
            throw new InjectedCrash();
        }
    }
}

final class InjectedCrash extends RuntimeException
{
}
