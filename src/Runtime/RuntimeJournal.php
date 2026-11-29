<?php

declare(strict_types=1);

namespace voku\AgentLoopRunner\Runtime;

use DateTimeImmutable;
use JsonException;
use RuntimeException;
use voku\AgentLoopRunner\RunnerLayout;

final readonly class RuntimeJournal
{
    public function __construct(private RunnerLayout $layout)
    {
    }

    public function load(string $taskId): ?RuntimeAttempt
    {
        $attempt = $this->readPath($this->layout->runtime($taskId));
        if ($attempt !== null && $attempt->taskId !== $taskId) {
            throw new CorruptRuntimeJournal('Runtime journal task identity does not match requested task.');
        }

        return $attempt;
    }

    public function save(RuntimeAttempt $attempt): void
    {
        $path = $this->layout->runtime($attempt->taskId);
        $this->withLock($path, function () use ($attempt, $path): void {
            $current = $this->readPath($path);
            if ($current !== null
                && $current->status === AttemptStatus::Cancelled
                && $current->sameAuthority(
                    $attempt->runId,
                    $attempt->contractRevision,
                    $attempt->executionPlanDigest,
                    $attempt->stageId,
                    $attempt->attempt,
                )
                && $attempt->status !== AttemptStatus::Cancelled) {
                throw new RuntimeException('PROCESS_CANCELLED: provider attempt was cancelled before its result was recorded.');
            }
            $this->writePath($path, $attempt);
        });
    }

    /**
     * Retires a runtime record whose workspace has been cleaned up.
     *
     * A record that outlives its workspace keeps describing an identity that can
     * no longer be reconciled, so every later run/resume fails STALE_RUN even
     * after the owner has legitimately re-authorized the work. Callers must have
     * verified the record is reconciled or cancelled before retiring it.
     */
    public function forget(string $taskId): void
    {
        $path = $this->layout->runtime($taskId);
        $this->withLock($path, static function () use ($path): void {
            if (is_file($path) && !unlink($path)) {
                throw new RuntimeException('Unable to retire runtime journal record.');
            }
        });
    }

    /**
     * Retires a `result_persisted` record whose Run, Contract revision or plan agent-loop has superseded. The record
     * is first written, unchanged, to an evidence copy together with the superseding identity, and only then removed;
     * the stale result is never submitted. The caller must have checked the projection under the Runner lock.
     *
     * @param array{run_id: non-empty-string, contract_revision: int, execution_plan_digest: non-empty-string} $supersededBy
     */
    public function retireSuperseded(RuntimeAttempt $expected, array $supersededBy): string
    {
        $path = $this->layout->runtime($expected->taskId);
        $evidence = $this->layout->retiredRuntime($expected->taskId, $expected->submissionId);

        return $this->withLock($path, function () use ($expected, $path, $evidence, $supersededBy): string {
            $current = $this->readPath($path);
            if ($current === null
                || $current->status !== AttemptStatus::ResultPersisted
                || $current->toArray() !== $expected->toArray()) {
                throw new RuntimeException('STALE_RUN: persisted result changed before it could be retired.');
            }
            $directory = dirname($evidence);
            if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
                throw new RuntimeException('Unable to create the retired runtime evidence directory.');
            }
            $json = json_encode([
                'kind' => 'superseded_result_persisted',
                'retired_at' => (new DateTimeImmutable())->format(DATE_ATOM),
                'superseded_by' => $supersededBy,
                'record' => $current->toArray(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (file_put_contents($evidence, $json . "\n", LOCK_EX) === false) {
                throw new RuntimeException('Unable to write retired runtime evidence; the record is kept.');
            }
            if (!unlink($path)) {
                throw new RuntimeException('Unable to retire runtime journal record.');
            }

            return $evidence;
        });
    }

    /**
     * Atomically verifies the exact active process observation, signals it, and
     * persists cancellation before coordinator state may advance.
     *
     * @param callable(RuntimeAttempt): bool $signal
     */
    public function cancel(RuntimeAttempt $expected, callable $signal): RuntimeAttempt
    {
        $path = $this->layout->runtime($expected->taskId);

        return $this->withLock($path, function () use ($expected, $path, $signal): RuntimeAttempt {
            $current = $this->readPath($path);
            if ($current === null
                || $current->status !== AttemptStatus::ProcessStarted
                || !$current->sameAuthority(
                    $expected->runId,
                    $expected->contractRevision,
                    $expected->executionPlanDigest,
                    $expected->stageId,
                    $expected->attempt,
                )
                || !hash_equals($current->submissionId, $expected->submissionId)
                || $current->process !== $expected->process) {
                throw new RuntimeException('PROCESS_FAILED: active process observation changed before cancellation.');
            }
            if (!$signal($current)) {
                throw new RuntimeException('PROCESS_FAILED: owned process no longer exists.');
            }

            $cancelled = new RuntimeAttempt(
                $current->taskId,
                $current->runId,
                $current->contractRevision,
                $current->executionPlanDigest,
                $current->stageId,
                $current->attempt,
                $current->hostId,
                $current->workspaceIdentity,
                $current->submissionId,
                AttemptStatus::Cancelled,
                $current->candidateRevision,
                $current->stageResult,
                $current->process,
                (new DateTimeImmutable())->format(DATE_ATOM),
                $current->completionEnvelope,
            );
            $this->writePath($path, $cancelled);

            return $cancelled;
        });
    }

    /**
     * Records, as attributed operator evidence, that the recorded provider process no longer exists.
     *
     * Same exact-observation check as cancel(), but nothing is signalled: the caller proves the process
     * is gone, and the attempt moves to the terminal Cancelled status so cleanup may retire it. No stage
     * result or completion envelope is created and nothing is submitted.
     *
     * @param callable(RuntimeAttempt): bool $identityIsGone
     */
    public function abandon(RuntimeAttempt $expected, string $by, string $reason, callable $identityIsGone): RuntimeAttempt
    {
        $by = trim($by);
        $reason = trim($reason);
        if ($by === '' || strlen($by) > 200 || $reason === '' || strlen($reason) > 1000) {
            throw new RuntimeException('PROCESS_FAILED: abandon needs a non-empty actor (max 200 bytes) and reason (max 1000 bytes).');
        }
        $path = $this->layout->runtime($expected->taskId);

        return $this->withLock($path, function () use ($expected, $path, $by, $reason, $identityIsGone): RuntimeAttempt {
            $current = $this->readPath($path);
            if ($current === null
                || $current->status !== AttemptStatus::ProcessStarted
                || !$current->sameAuthority(
                    $expected->runId,
                    $expected->contractRevision,
                    $expected->executionPlanDigest,
                    $expected->stageId,
                    $expected->attempt,
                )
                || !hash_equals($current->submissionId, $expected->submissionId)
                || $current->process !== $expected->process) {
                throw new RuntimeException('PROCESS_FAILED: active process observation changed before abandon.');
            }
            if (!$identityIsGone($current)) {
                throw new RuntimeException('PROCESS_FAILED: recorded process is still running; use cancel.');
            }

            $now = (new DateTimeImmutable())->format(DATE_ATOM);
            $abandoned = new RuntimeAttempt(
                $current->taskId,
                $current->runId,
                $current->contractRevision,
                $current->executionPlanDigest,
                $current->stageId,
                $current->attempt,
                $current->hostId,
                $current->workspaceIdentity,
                $current->submissionId,
                AttemptStatus::Cancelled,
                $current->candidateRevision,
                $current->stageResult,
                [...$current->process, 'abandoned_by' => $by, 'abandoned_reason' => $reason, 'abandoned_at' => $now],
                $now,
                $current->completionEnvelope,
            );
            $this->writePath($path, $abandoned);

            return $abandoned;
        });
    }

    /**
     * Operator exit for a journalled result that agent-loop refuses on every resubmission. Without it, a
     * `result_persisted` attempt is replayed and refused forever, and neither `abandon` nor `cleanup` accepts it.
     *
     * `$ownerVerdict` resubmits the persisted result once, under this lock, and returns null when agent-loop
     * accepts it, or the refusal message. Runner does not interpret the refusal: agent-loop alone decides which
     * results it accepts. Accepted moves the attempt to `reconciled_accepted` and abandons nothing; refused moves
     * it to the terminal Cancelled status with the operator's actor and reason and Loop's refusal text. `cleanup` may
     * then retire it, but only from a clean Run worktree: a mutating stage's edits must be inspected and discarded
     * by the operator first.
     *
     * @param callable(RuntimeAttempt): ?string $ownerVerdict
     */
    public function abandonRefusedResult(RuntimeAttempt $expected, string $by, string $reason, callable $ownerVerdict): RuntimeAttempt
    {
        $by = trim($by);
        $reason = trim($reason);
        if ($by === '' || strlen($by) > 200 || $reason === '' || strlen($reason) > 1000) {
            throw new RuntimeException('PROCESS_FAILED: abandon needs a non-empty actor (max 200 bytes) and reason (max 1000 bytes).');
        }
        $path = $this->layout->runtime($expected->taskId);

        return $this->withLock($path, function () use ($expected, $path, $by, $reason, $ownerVerdict): RuntimeAttempt {
            $current = $this->readPath($path);
            if ($current === null
                || $current->status !== AttemptStatus::ResultPersisted
                || $current->stageResult === null
                || !$current->sameAuthority(
                    $expected->runId,
                    $expected->contractRevision,
                    $expected->executionPlanDigest,
                    $expected->stageId,
                    $expected->attempt,
                )
                || !hash_equals($current->submissionId, $expected->submissionId)
                || $current->stageResult !== $expected->stageResult) {
                throw new RuntimeException('STALE_RUN: persisted result changed before abandon.');
            }

            $now = (new DateTimeImmutable())->format(DATE_ATOM);
            $refusal = $ownerVerdict($current);
            if ($refusal === null) {
                $accepted = $this->copyWithStatus($current, AttemptStatus::ReconciledAccepted, $current->process, $now);
                $this->writePath($path, $accepted);

                return $accepted;
            }

            $abandoned = $this->copyWithStatus(
                $current,
                AttemptStatus::Cancelled,
                [
                    ...$current->process,
                    'abandoned_by' => $by,
                    'abandoned_reason' => $reason,
                    'abandoned_at' => $now,
                    // Loop's own words, kept as evidence and never interpreted; bounded like the operator reason.
                    'abandoned_owner_refusal' => self::boundedRefusal($refusal),
                ],
                $now,
            );
            $this->writePath($path, $abandoned);

            return $abandoned;
        });
    }

    /** @return non-empty-string */
    private static function boundedRefusal(string $refusal): string
    {
        $refusal = trim($refusal);
        if (strlen($refusal) > 1000) {
            $refusal = mb_strcut($refusal, 0, 997, 'UTF-8') . '...';
        }

        return $refusal === '' ? 'agent-loop refused the result without a message.' : $refusal;
    }

    /** @param array{pid?: int, started_at?: non-empty-string, exited_at?: non-empty-string, exit_code?: int, timed_out?: bool, stdout_log?: non-empty-string, stderr_log?: non-empty-string, stdout_sha256?: non-empty-string, stderr_sha256?: non-empty-string, stdout_truncated?: bool, stderr_truncated?: bool, process_fingerprint?: non-empty-string, model?: non-empty-string, reasoning_effort?: non-empty-string, abandoned_by?: non-empty-string, abandoned_reason?: non-empty-string, abandoned_at?: non-empty-string, abandoned_owner_refusal?: non-empty-string} $process */
    private function copyWithStatus(RuntimeAttempt $current, AttemptStatus $status, array $process, string $now): RuntimeAttempt
    {
        return new RuntimeAttempt(
            $current->taskId,
            $current->runId,
            $current->contractRevision,
            $current->executionPlanDigest,
            $current->stageId,
            $current->attempt,
            $current->hostId,
            $current->workspaceIdentity,
            $current->submissionId,
            $status,
            $current->candidateRevision,
            $current->stageResult,
            $process,
            $now,
            $current->completionEnvelope,
        );
    }

    private function readPath(string $path): ?RuntimeAttempt
    {
        if (!is_file($path)) {
            return null;
        }
        $json = file_get_contents($path);
        if (!is_string($json)) {
            throw new CorruptRuntimeJournal('Unable to read runtime journal.');
        }
        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new CorruptRuntimeJournal('Runtime journal is not valid JSON.', 0, $exception);
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new CorruptRuntimeJournal('Runtime journal must be a JSON object.');
        }
        $object = [];
        foreach ($data as $key => $value) {
            if (!is_string($key)) {
                throw new CorruptRuntimeJournal('Runtime journal keys must be strings.');
            }
            $object[$key] = $value;
        }

        return RuntimeAttempt::fromArray($object);
    }

    private function writePath(string $path, RuntimeAttempt $attempt): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create runtime journal directory.');
        }
        try {
            $json = json_encode(
                $attempt->toArray(),
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
            ) . "\n";
        } catch (JsonException $exception) {
            throw new RuntimeException('Unable to encode runtime journal.', 0, $exception);
        }
        $temporary = $path . '.tmp-' . bin2hex(random_bytes(8));
        $handle = fopen($temporary, 'xb');
        if ($handle === false) {
            throw new RuntimeException('Unable to create runtime journal temporary file.');
        }
        $complete = false;
        try {
            if (fwrite($handle, $json) !== strlen($json)
                || !fflush($handle)
                || (function_exists('fsync') && !fsync($handle))) {
                throw new RuntimeException('Unable to durably write runtime journal.');
            }
            $complete = true;
        } finally {
            fclose($handle);
            if (!$complete && is_file($temporary)) {
                unlink($temporary);
            }
        }
        if (!chmod($temporary, 0o600)) {
            unlink($temporary);
            throw new RuntimeException('Unable to secure runtime journal temporary file permissions.');
        }
        if (!rename($temporary, $path)) {
            unlink($temporary);
            throw new RuntimeException('Unable to atomically replace runtime journal.');
        }
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withLock(string $path, callable $callback): mixed
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create runtime journal directory.');
        }
        $lockPath = $path . '.lock';
        $handle = fopen($lockPath, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('Unable to open runtime journal lock.');
        }
        try {
            if (!chmod($lockPath, 0o600)) {
                throw new RuntimeException('Unable to secure runtime journal lock permissions.');
            }
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Unable to lock runtime journal.');
            }
            try {
                return $callback();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }
}
