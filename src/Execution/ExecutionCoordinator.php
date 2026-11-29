<?php

declare(strict_types=1);

namespace voku\AgentLoopRunner\Execution;

use DateTimeImmutable;
use RuntimeException;
use voku\AgentLoop\Execution\ExecutionEnvironmentObservation;
use voku\AgentLoop\Execution\ExecutionEnvironmentTool;
use voku\AgentLoop\Execution\ExecutionProjection;
use voku\AgentLoop\Execution\ExecutionStageKind;
use voku\AgentLoop\Execution\StageCandidateObservation;
use voku\AgentLoop\Execution\StageExecutionBundle;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Execution\StageResult;
use voku\AgentLoopRunner\Config\RunnerConfig;
use voku\AgentLoopRunner\Diagnostics\DiagnosticLogStore;
use voku\AgentLoopRunner\Host\HostAdapter;
use voku\AgentLoopRunner\Host\HostExecutionRequest;
use voku\AgentLoopRunner\Process\EnvironmentProjector;
use voku\AgentLoopRunner\Process\ProcessSupervisor;
use voku\AgentLoopRunner\RunnerLayout;
use voku\AgentLoopRunner\Runtime\AttemptStatus;
use voku\AgentLoopRunner\Runtime\JournalProcessObserver;
use voku\AgentLoopRunner\Runtime\RunExecutionLock;
use voku\AgentLoopRunner\Runtime\RuntimeAttempt;
use voku\AgentLoopRunner\Runtime\RuntimeJournal;
use voku\AgentLoopRunner\Workspace\ManagedWorkspace;
use voku\AgentLoopRunner\Workspace\RunWorkspaceManager;
use voku\AgentLoopRunner\Workspace\WorkspaceArtifactObserver;

final readonly class ExecutionCoordinator
{
    /** @param array<string, HostAdapter> $hosts */
    public function __construct(
        private ExecutionGatewayPort $gateway,
        private RuntimeJournal $journal,
        private RunWorkspaceManager $workspaces,
        private CompletionEnvelopeParser $parser,
        private RunnerConfig $config,
        private array $hosts,
        private ProcessSupervisor $supervisor,
        private DiagnosticLogStore $logs,
        private CoordinatorHook $hook = new NullCoordinatorHook(),
        private int $iterationLimit = 64,
    ) {
    }

    public function run(string $taskId): ExecutionProjection
    {
        return $this->withExecutionLock($taskId);
    }

    public function resume(string $taskId): ExecutionProjection
    {
        return $this->withExecutionLock($taskId);
    }

    /**
     * Resume only if the locked owner projection still matches the exact
     * resolved Attention snapshot accepted by the foreground watcher.
     */
    public function resumeExpected(string $taskId, ExecutionProjection $expected): ExecutionProjection
    {
        return $this->withExecutionLock($taskId, $expected);
    }

    private function withExecutionLock(string $taskId, ?ExecutionProjection $expected = null): ExecutionProjection
    {
        $lock = RunExecutionLock::acquire(new RunnerLayout($this->workspaces->projectRoot()), $taskId);
        try {
            return $this->reconcile($taskId, $expected);
        } finally {
            $lock->release();
        }
    }

    private function reconcile(string $taskId, ?ExecutionProjection $expected = null): ExecutionProjection
    {
        for ($iteration = 0; $iteration < $this->iterationLimit; ++$iteration) {
            $projection = $this->gateway->projection($taskId);
            if ($expected !== null) {
                $this->assertExpectedProjection($projection, $expected);
                // Only the first owner read requires an exact watched binding:
                // subsequent iterations may advance legitimate deterministic stages.
                $expected = null;
            }
            $local = $this->journal->load($taskId);
            if ($local !== null && $local->taskId !== $projection->taskId) {
                throw new RuntimeException('STALE_RUN: runtime task identity conflicts with authoritative projection.');
            }
            if ($projection->attention !== null) {
                throw new WaitingForAttention($projection);
            }
            if ($projection->complete()) {
                return $projection;
            }
            $stageId = $projection->currentStageId;
            if ($stageId === null) {
                return $projection;
            }

            if ($local !== null) {
                $samePlan = $local->runId === $projection->runId
                    && $local->contractRevision === $projection->contractRevision
                    && $local->executionPlanDigest === $projection->executionPlanDigest;
                if (!$samePlan) {
                    // Name the recovery: this state is reached by legitimate owner
                    // action (a superseded Contract starts a new Run), and a bare
                    // refusal leaves the task with no visible way forward.
                    throw new RuntimeException(
                        'STALE_RUN: runtime identity conflicts with authoritative projection.'
                        . ' Run "agent-loop-runner cleanup ' . $taskId . '" to retire the reconciled workspace and record.'
                    );
                }
                if ($local->stageId !== $stageId || $local->attempt !== $projection->currentAttempt) {
                    $this->journal->save($this->copy($local, AttemptStatus::ReconciledAccepted));
                    $local = null;
                }
                if ($local !== null && $local->stageResult !== null) {
                    $this->gateway->submitStageResult($this->restoreResult($local->stageResult));
                    $this->journal->save($this->copy($local, AttemptStatus::SubmissionAttempted));
                    continue;
                }
            }

            $bundle = $this->gateway->prepareStage($taskId, $stageId);
            if ($bundle->kind === ExecutionStageKind::DETERMINISTIC) {
                if ($bundle->baseCommit === null) {
                    throw new RuntimeException('TRANSITION_REJECTED: deterministic stage bundle has no governed base commit.');
                }
                // Loop validates the governed candidate where it lives: the Run worktree, never the user's checkout.
                $verifyWorkspace = $this->workspaces->acquire(
                    $bundle->taskId,
                    $bundle->runId,
                    $bundle->baseCommit,
                    $bundle->stageId,
                    $bundle->attempt,
                    false,
                    $bundle->candidateRevision,
                );
                $this->gateway->runDeterministicStage($taskId, $stageId, $verifyWorkspace->lease->path);
                continue;
            }
            $baseCommit = $bundle->baseCommit;
            $roleId = $bundle->roleId;
            if ($baseCommit === null || $roleId === null) {
                throw new RuntimeException('TRANSITION_REJECTED: agent stage bundle is incomplete.');
            }
            $this->assertRepositoryRoot($bundle);

            $workspace = null;
            try {
                if ($local !== null && in_array($local->status, [AttemptStatus::ProcessExited, AttemptStatus::CandidateObserved], true)) {
                    if ($local->completionEnvelope === null) {
                        throw new RuntimeException('PROCESS_FAILED: prior process exit has no durable parsed completion envelope.');
                    }
                    $workspace = $this->workspaces->resumeAfterProcess(
                        $bundle->taskId,
                        $bundle->runId,
                        $baseCommit,
                        $bundle->stageId,
                        $bundle->attempt,
                        $bundle->mayMutate,
                        $bundle->candidateRevision,
                        $local->status === AttemptStatus::CandidateObserved ? $local->candidateRevision : null,
                    );
                    $attempt = $local;
                    $envelope = $this->restoreEnvelope($local->completionEnvelope);
                } else {
                    if ($local !== null && $local->status !== AttemptStatus::Prepared) {
                        throw new RuntimeException('PROCESS_FAILED: incomplete prior process observation requires operator evidence.');
                    }
                    $primaryHostId = $this->config->hostForRole($roleId);
                    $modelPolicy = $this->config->modelPolicyForRole($roleId);
                    $host = $this->hosts[$primaryHostId] ?? null;
                    if (!$host instanceof HostAdapter) {
                        throw new RuntimeException('HOST_UNAVAILABLE: ' . $primaryHostId);
                    }

                    $environment = (new EnvironmentProjector())->project($this->config->environmentAllowlist);
                    // Capacity is an execution gate. Probe before creating a
                    // Run worktree so a hard break leaves no orphaned workspace
                    // or Runner observation behind.
                    $availability = $host->probe($this->supervisor, $bundle->repositoryRoot, $environment);
                    if (!$availability->available()) {
                        throw new RuntimeException('HOST_UNAVAILABLE: ' . $primaryHostId);
                    }

                    $hostId = $primaryHostId;
                    if ($availability->isNearLimit($this->config->quotaUsageThreshold)) {
                        $fallbackHostId = $this->config->fallbackHostForRole($roleId);
                        $fallbackHost = $fallbackHostId !== null ? ($this->hosts[$fallbackHostId] ?? null) : null;
                        $fallbackAvailability = null;
                        if ($fallbackHost instanceof HostAdapter && $fallbackHostId !== $primaryHostId) {
                            $fallbackAvailability = $fallbackHost->probe($this->supervisor, $bundle->repositoryRoot, $environment);
                        }

                        if ($fallbackAvailability !== null
                            && $fallbackAvailability->available()
                            && !$fallbackAvailability->isNearLimit($this->config->quotaUsageThreshold)
                        ) {
                            $hostId = $fallbackHostId;
                            $host = $fallbackHost;
                            $availability = $fallbackAvailability;
                        } else {
                            throw $this->quotaHardBreakException($roleId, $primaryHostId, $availability, $fallbackHostId, $fallbackAvailability);
                        }
                    }
                    $workspace = $this->workspaces->acquire(
                        $bundle->taskId,
                        $bundle->runId,
                        $baseCommit,
                        $bundle->stageId,
                        $bundle->attempt,
                        $bundle->mayMutate,
                        $bundle->candidateRevision,
                    );
                    $candidateAfterProbe = $this->workspaces->candidateAfter($workspace);
                    if (!hash_equals($bundle->candidateRevision, $candidateAfterProbe)) {
                        throw new RuntimeException('STALE_WORKSPACE: host probe changed the isolated workspace before prompt finalization.');
                    }
                    $bundle = $this->gateway->prepareStageForEnvironment(
                        $taskId,
                        $stageId,
                        new ExecutionEnvironmentObservation(
                            $bundle->taskId,
                            $bundle->runId,
                            $bundle->contractRevision,
                            $bundle->executionPlanDigest,
                            $bundle->stageId,
                            $bundle->attempt,
                            $bundle->candidateRevision,
                            $hostId,
                            [new ExecutionEnvironmentTool($hostId, true, $availability->version)],
                        ),
                    );
                    if ($bundle->environmentObservationDigest === null) {
                        throw new RuntimeException('TRANSITION_REJECTED: environment-aware stage bundle is missing observation lineage.');
                    }
                    if ($bundle->baseCommit !== $baseCommit || $bundle->roleId !== $roleId) {
                        throw new RuntimeException('STALE_ENVIRONMENT_OBSERVATION: environment-aware stage identity changed after workspace acquisition.');
                    }
                    $this->assertRepositoryRoot($bundle);

                    $submissionId = $local !== null
                        ? $local->submissionId
                        : $this->submissionId($bundle->taskId, $bundle->runId, $bundle->stageId, $bundle->attempt);
                    $attempt = new RuntimeAttempt(
                        $bundle->taskId,
                        $bundle->runId,
                        $bundle->contractRevision,
                        $bundle->executionPlanDigest,
                        $bundle->stageId,
                        $bundle->attempt,
                        $hostId,
                        hash('sha256', $workspace->lease->path),
                        $submissionId,
                    );
                    $this->journal->save($attempt);
                    $this->hook->reached('before_process_start');
                    $result = $host->execute(
                        new HostExecutionRequest(
                            $roleId,
                            $workspace->lease->path,
                            $bundle->prompt,
                            $environment,
                            $this->config->timeoutSeconds,
                            new JournalProcessObserver($this->journal, $attempt),
                            $modelPolicy?->model,
                            $modelPolicy?->reasoningEffort,
                            $bundle->mayMutate,
                            $bundle->requiredValidation,
                        ),
                        $this->supervisor,
                    );
                    $this->throwIfCancelled($attempt);
                    $this->hook->reached('after_cancellation_check');
                    if ($result->process->startedAt === '' || $result->process->finishedAt === '') {
                        throw new RuntimeException('PROCESS_FAILED: process evidence is incomplete.');
                    }
                    $processIdentityEvidence = [];
                    if ($bundle->contextIdRequired) {
                        $startedAttempt = $this->journal->load($attempt->taskId);
                        if (!$startedAttempt instanceof RuntimeAttempt
                            || $startedAttempt->status !== AttemptStatus::ProcessStarted
                            || !$startedAttempt->sameAuthority(
                                $attempt->runId,
                                $attempt->contractRevision,
                                $attempt->executionPlanDigest,
                                $attempt->stageId,
                                $attempt->attempt,
                            )
                            || !hash_equals($attempt->submissionId, $startedAttempt->submissionId)
                            || !hash_equals($attempt->hostId, $startedAttempt->hostId)
                        ) {
                            $this->throwIfCancelled($attempt);
                            throw new RuntimeException('PROCESS_FAILED: durable process start evidence is missing or stale.');
                        }
                        $observedPid = $startedAttempt->process['pid'] ?? null;
                        $observedStartedAt = $startedAttempt->process['started_at'] ?? null;
                        if (!is_int($observedPid)
                            || !is_string($observedStartedAt)
                            || !hash_equals($result->process->startedAt, $observedStartedAt)
                        ) {
                            throw new RuntimeException('PROCESS_FAILED: durable process start evidence conflicts with process result.');
                        }
                        $processIdentityEvidence['pid'] = $observedPid;
                        $observedFingerprint = $startedAttempt->process['process_fingerprint'] ?? null;
                        if (is_string($observedFingerprint)) {
                            $processIdentityEvidence['process_fingerprint'] = $observedFingerprint;
                        }
                    }

                    $logEvidence = $this->logs->persist(
                        $attempt->taskId,
                        $attempt->runId,
                        $attempt->stageId,
                        $attempt->attempt,
                        $result->process->stdout,
                        $result->process->stderr,
                    );
                    $processEvidence = array_merge(
                        $processIdentityEvidence,
                        [
                            'started_at' => $result->process->startedAt,
                            'exited_at' => $result->process->finishedAt,
                            'exit_code' => $result->process->exitCode,
                            'timed_out' => $result->process->timedOut,
                        ],
                        array_filter([
                            'model' => $modelPolicy?->model,
                            'reasoning_effort' => $modelPolicy?->reasoningEffort,
                        ], static fn (mixed $value): bool => is_string($value) && $value !== ''),
                        $logEvidence,
                    );
                    if ($result->process->timedOut) {
                        $this->journal->save(new RuntimeAttempt(
                            $attempt->taskId,
                            $attempt->runId,
                            $attempt->contractRevision,
                            $attempt->executionPlanDigest,
                            $attempt->stageId,
                            $attempt->attempt,
                            $attempt->hostId,
                            $attempt->workspaceIdentity,
                            $attempt->submissionId,
                            AttemptStatus::ProcessExited,
                            null,
                            null,
                            $processEvidence,
                        ));
                        throw new RuntimeException('PROCESS_TIMEOUT: host process timed out.');
                    }
                    if (!$result->process->successful()) {
                        $this->journal->save(new RuntimeAttempt(
                            $attempt->taskId,
                            $attempt->runId,
                            $attempt->contractRevision,
                            $attempt->executionPlanDigest,
                            $attempt->stageId,
                            $attempt->attempt,
                            $attempt->hostId,
                            $attempt->workspaceIdentity,
                            $attempt->submissionId,
                            AttemptStatus::ProcessExited,
                            null,
                            null,
                            $processEvidence,
                        ));
                        throw new RuntimeException('PROCESS_FAILED: host exited ' . $result->process->exitCode . '.');
                    }
                    $accepted = array_map(
                        static fn (StageOutcome $outcome): string => $outcome->value,
                        $bundle->acceptedOutcomes,
                    );
                    $marker = rtrim($bundle->completionMarker);
                    if ($accepted === [] || $marker === '') {
                        throw new RuntimeException('TRANSITION_REJECTED: bundle completion protocol is empty.');
                    }
                    $envelope = $this->parser->parse($result->process->stdout, $accepted, $marker);
                    $attempt = new RuntimeAttempt(
                        $attempt->taskId,
                        $attempt->runId,
                        $attempt->contractRevision,
                        $attempt->executionPlanDigest,
                        $attempt->stageId,
                        $attempt->attempt,
                        $attempt->hostId,
                        $attempt->workspaceIdentity,
                        $attempt->submissionId,
                        AttemptStatus::ProcessExited,
                        null,
                        null,
                        $processEvidence,
                        '',
                        $envelope->toArray(),
                    );
                    $this->journal->save($attempt);
                    $this->hook->reached('after_process_exit');
                }

                $candidate = $attempt->status === AttemptStatus::CandidateObserved
                    ? $attempt->candidateRevision
                    : $this->workspaces->candidateAfter($workspace);
                if (!is_string($candidate) || $candidate === '') {
                    throw new RuntimeException('PROCESS_FAILED: process candidate observation is incomplete.');
                }
                if ($attempt->status !== AttemptStatus::CandidateObserved) {
                    $attempt = new RuntimeAttempt(
                        $attempt->taskId,
                        $attempt->runId,
                        $attempt->contractRevision,
                        $attempt->executionPlanDigest,
                        $attempt->stageId,
                        $attempt->attempt,
                        $attempt->hostId,
                        $attempt->workspaceIdentity,
                        $attempt->submissionId,
                        AttemptStatus::CandidateObserved,
                        $candidate,
                        null,
                        $attempt->process,
                        '',
                        $envelope->toArray(),
                    );
                    $this->journal->save($attempt);
                }
                $this->hook->reached('after_candidate_observation');

                if (!hash_equals($bundle->candidateRevision, $candidate)) {
                    $this->gateway->recordStageCandidate(new StageCandidateObservation(
                        $bundle->taskId,
                        $bundle->runId,
                        $bundle->contractRevision,
                        $bundle->executionPlanDigest,
                        $bundle->stageId,
                        $bundle->attempt,
                        $bundle->candidateRevision,
                        $candidate,
                    ));
                }

                $artifactReferences = [];
                $artifactObserver = new WorkspaceArtifactObserver();
                foreach ($artifactObserver->observe(
                    $bundle,
                    $workspace->lease->path,
                    $candidate,
                    $envelope->artifactReferences,
                ) as $observation) {
                    $artifactReferences[] = $this->gateway->recordStageArtifact($observation);
                }
                $this->hook->reached('after_evidence_registration');

                $recheckedCandidate = $this->workspaces->candidateAfter($workspace);
                if (!hash_equals($candidate, $recheckedCandidate)) {
                    throw new RuntimeException('STALE_WORKSPACE: Run workspace changed after evidence registration.');
                }

                $stageResult = new StageResult(
                    $attempt->submissionId,
                    $bundle->taskId,
                    $bundle->runId,
                    $bundle->contractRevision,
                    $bundle->executionPlanDigest,
                    $bundle->stageId,
                    $bundle->attempt,
                    StageOutcome::from($envelope->outcome),
                    $candidate,
                    $artifactReferences,
                    [],
                    $envelope->summary,
                    $this->contextId($bundle, $attempt),
                    observations: $envelope->observations,
                );
                $persisted = new RuntimeAttempt(
                    $attempt->taskId,
                    $attempt->runId,
                    $attempt->contractRevision,
                    $attempt->executionPlanDigest,
                    $attempt->stageId,
                    $attempt->attempt,
                    $attempt->hostId,
                    $attempt->workspaceIdentity,
                    $attempt->submissionId,
                    AttemptStatus::ResultPersisted,
                    $candidate,
                    $stageResult->toArray(),
                    $attempt->process,
                    '',
                    $envelope->toArray(),
                );
                $this->journal->save($persisted);
                $this->hook->reached('after_result_persisted');
                $this->gateway->submitStageResult($stageResult);
                $this->hook->reached('after_submission_accepted');
                $this->journal->save($this->copy($persisted, AttemptStatus::ReconciledAccepted));
                $this->hook->reached('after_reconciled_accepted');
            } finally {
                $workspace?->mutationLock?->release();
            }
        }

        throw new RuntimeException('TRANSITION_REJECTED: execution iteration limit reached.');
    }

    /**
     * Must run UNDER the Runner execution lock and before journal reconciliation,
     * workspace acquisition, deterministic stages or provider invocation.
     */
    private function assertExpectedProjection(ExecutionProjection $current, ExecutionProjection $expected): void
    {
        if ($current->attention !== null
            || $current->taskId !== $expected->taskId
            || $current->runId !== $expected->runId
            || $current->contractRevision !== $expected->contractRevision
            || $current->profile !== $expected->profile
            || !hash_equals($current->executionPlanDigest, $expected->executionPlanDigest)
            || $current->currentStageId !== $expected->currentStageId
            || $current->currentAttempt !== $expected->currentAttempt
            || !hash_equals($current->candidateRevision, $expected->candidateRevision)) {
            throw new RuntimeException('STALE_RUN: watched owner binding changed before locked Runner resume.');
        }
    }

    private function assertRepositoryRoot(StageExecutionBundle $bundle): void
    {
        $configuredRoot = realpath($this->workspaces->projectRoot());
        $bundleRoot = realpath($bundle->repositoryRoot);
        if (!is_string($configuredRoot) || !is_string($bundleRoot) || $configuredRoot !== $bundleRoot) {
            throw new RuntimeException('STALE_WORKSPACE: bundle repository root conflicts with configured project root.');
        }
    }

    private function contextId(StageExecutionBundle $bundle, RuntimeAttempt $attempt): ?string
    {
        if (!$bundle->contextIdRequired) {
            return null;
        }

        $pid = $attempt->process['pid'] ?? null;
        $startedAt = $attempt->process['started_at'] ?? null;
        if (!is_int($pid) || !is_string($startedAt)) {
            throw new RuntimeException(
                'PROCESS_FAILED: required context identity has no durable process start evidence.',
            );
        }

        $identity = [
            (string) $pid,
            $startedAt,
        ];
        $fingerprint = $attempt->process['process_fingerprint'] ?? null;
        if (is_string($fingerprint)) {
            $identity[] = $fingerprint;
        }

        return 'runner-context:sha256:' . hash('sha256', implode("\0", $identity));
    }

    private function throwIfCancelled(RuntimeAttempt $attempt): void
    {
        $current = $this->journal->load($attempt->taskId);
        if ($current !== null
            && $current->status === AttemptStatus::Cancelled
            && $current->sameAuthority(
                $attempt->runId,
                $attempt->contractRevision,
                $attempt->executionPlanDigest,
                $attempt->stageId,
                $attempt->attempt,
            )
            && hash_equals($current->submissionId, $attempt->submissionId)) {
            throw new RuntimeException('PROCESS_CANCELLED: provider attempt was cancelled while it was running.');
        }
    }

    private function submissionId(string $task, string $run, string $stage, int $attempt): string
    {
        return 'runner-' . hash('sha256', implode("\0", [
            $task,
            $run,
            $stage,
            (string) $attempt,
            bin2hex(random_bytes(16)),
        ]));
    }

    private function copy(RuntimeAttempt $attempt, AttemptStatus $status): RuntimeAttempt
    {
        return new RuntimeAttempt(
            $attempt->taskId,
            $attempt->runId,
            $attempt->contractRevision,
            $attempt->executionPlanDigest,
            $attempt->stageId,
            $attempt->attempt,
            $attempt->hostId,
            $attempt->workspaceIdentity,
            $attempt->submissionId,
            $status,
            $attempt->candidateRevision,
            $attempt->stageResult,
            $attempt->process,
            (new DateTimeImmutable())->format(DATE_ATOM),
            $attempt->completionEnvelope,
        );
    }

    /** @param array<string, mixed> $data */
    private function restoreResult(array $data): StageResult
    {
        foreach (['submission_id', 'task_id', 'run_id', 'contract_revision', 'execution_plan_digest', 'stage_id', 'attempt', 'outcome', 'candidate_revision', 'artifact_references', 'validation_references', 'summary'] as $key) {
            if (!array_key_exists($key, $data)) {
                throw new RuntimeException('INVALID_STAGE_RESULT: persisted result is incomplete.');
            }
        }
        if (!is_string($data['submission_id'])
            || !is_string($data['task_id'])
            || !is_string($data['run_id'])
            || !is_int($data['contract_revision'])
            || !is_string($data['execution_plan_digest'])
            || !is_string($data['stage_id'])
            || !is_int($data['attempt'])
            || !is_string($data['outcome'])
            || !is_string($data['candidate_revision'])
            || !is_array($data['artifact_references'])
            || !is_array($data['validation_references'])
            || !is_string($data['summary'])) {
            throw new RuntimeException('INVALID_STAGE_RESULT: persisted result types are invalid.');
        }
        $artifacts = $this->strings($data['artifact_references']);
        $validation = $this->strings($data['validation_references']);
        $contextId = $data['context_id'] ?? null;
        if ($contextId !== null && (!is_string($contextId) || $contextId === '')) {
            throw new RuntimeException('INVALID_STAGE_RESULT: persisted context id is invalid.');
        }
        // StageResult::toArray() writes `observations` only when there are some; a result persisted before Runner
        // carried them has none.
        $observations = $data['observations'] ?? [];
        if (!is_array($observations) || !array_is_list($observations)) {
            throw new RuntimeException('INVALID_STAGE_RESULT: persisted observations are invalid.');
        }

        return new StageResult(
            $data['submission_id'],
            $data['task_id'],
            $data['run_id'],
            $data['contract_revision'],
            $data['execution_plan_digest'],
            $data['stage_id'],
            $data['attempt'],
            StageOutcome::from($data['outcome']),
            $data['candidate_revision'],
            $artifacts,
            $validation,
            $data['summary'],
            $contextId,
            observations: $this->strings($observations),
        );
    }

    /**
     * @param array{outcome: non-empty-string, summary: non-empty-string, artifact_references: list<non-empty-string>, validation_references: list<non-empty-string>, observations?: list<non-empty-string>} $data
     */
    private function restoreEnvelope(array $data): CompletionEnvelope
    {
        return new CompletionEnvelope(
            $data['outcome'],
            $data['summary'],
            $data['artifact_references'],
            $data['validation_references'],
            $data['observations'] ?? [],
        );
    }

    /**
     * @param array<mixed> $values
     * @return list<non-empty-string>
     */
    private function strings(array $values): array
    {
        $result = [];
        foreach ($values as $value) {
            if (!is_string($value) || $value === '') {
                throw new RuntimeException('INVALID_STAGE_RESULT: persisted references are invalid.');
            }
            $result[] = $value;
        }

        return $result;
    }

    private function quotaHardBreakException(
        string $roleId,
        string $primaryHostId,
        \voku\AgentLoopRunner\Host\HostAvailability $primaryAvailability,
        ?string $fallbackHostId,
        ?\voku\AgentLoopRunner\Host\HostAvailability $fallbackAvailability,
    ): RuntimeException {
        $usagePercent = $primaryAvailability->usageRatio() !== null
            ? sprintf('%.1f%%', $primaryAvailability->usageRatio() * 100)
            : '>= 95.0%';
        $thresholdPercent = sprintf('%.1f%%', $this->config->quotaUsageThreshold * 100);
        $resetInfo = '';
        if ($primaryAvailability->resetAt !== null) {
            $secondsRemaining = max(0, $primaryAvailability->resetAt - time());
            $resetUtc = gmdate('Y-m-d H:i:s \U\T\C', $primaryAvailability->resetAt);
            $resetInfo = sprintf(' Quota resets at %s (in ~%d minutes).', $resetUtc, (int) ceil($secondsRemaining / 60));
        }

        $lines = [];
        $lines[] = sprintf(
            "QUOTA_LIMIT_REACHED: Host '%s' for role '%s' has reached %s token/quota usage (threshold: %s).",
            $primaryHostId,
            $roleId,
            $usagePercent,
            $thresholdPercent,
        );
        $lines[] = sprintf(
            'Execution was halted before starting to prevent the task from failing mid-execution.%s',
            $resetInfo,
        );

        if ($fallbackHostId === null) {
            $lines[] = sprintf("No fallback host is configured for role '%s'.", $roleId);
            $lines[] = "To configure a fallback host, add 'role_fallbacks' or 'fallback' in .agent-loop-runner/config.json:";
            $lines[] = sprintf("  {\n    \"role_fallbacks\": {\n      \"%s\": \"<fallback-host>\"\n    }\n  }", $roleId);
            $lines[] = sprintf("  or under hosts:\n  {\n    \"hosts\": {\n      \"%s\": {\n        \"fallback\": \"<fallback-host>\"\n      }\n    }\n  }", $primaryHostId);
            $lines[] = 'Supported hosts: codex, claude, opencode, agy.';
            $lines[] = 'Alternatively, wait until the quota resets before retrying.';
        } else {
            $fallbackReason = $fallbackAvailability === null
                ? 'host is unavailable'
                : (!$fallbackAvailability->available()
                    ? ($fallbackAvailability->failure ?? 'host is unavailable')
                    : sprintf('usage is also near limit (%s)', $fallbackAvailability->usageRatio() !== null ? sprintf('%.1f%%', $fallbackAvailability->usageRatio() * 100) : '>= 95.0%'));
            $lines[] = sprintf(
                "Configured fallback host '%s' could not be used: %s.",
                $fallbackHostId,
                $fallbackReason,
            );
            $lines[] = 'Please configure an alternative available host or wait until quota resets.';
        }

        return new RuntimeException(implode("\n", $lines));
    }
}
