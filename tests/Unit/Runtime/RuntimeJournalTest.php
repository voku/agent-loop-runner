<?php

declare(strict_types=1);

namespace voku\AgentLoopRunner\Tests\Unit\Runtime;

use PHPUnit\Framework\TestCase;
use voku\AgentLoopRunner\RunnerLayout;
use voku\AgentLoopRunner\Runtime\AttemptStatus;
use voku\AgentLoopRunner\Runtime\CorruptRuntimeJournal;
use voku\AgentLoopRunner\Runtime\RuntimeAttempt;
use voku\AgentLoopRunner\Runtime\RuntimeJournal;

final class RuntimeJournalTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-runner-journal-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o700, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->root)) {
            exec('rm -rf ' . escapeshellarg($this->root));
        }
    }

    public function testRoundTripsAttempt(): void
    {
        $journal = new RuntimeJournal(new RunnerLayout($this->root));
        $attempt = new RuntimeAttempt(
            'TASK-1',
            'run-1',
            1,
            'sha256:plan',
            'builder',
            1,
            'codex',
            'workspace-hash',
            'submission-uuid',
            AttemptStatus::Prepared,
            'candidate-1',
            ['accepted' => true],
            ['pid' => 1234],
            '2026-08-23T20:00:00+00:00',
            [
                'outcome' => 'done',
                'summary' => 'fixture',
                'artifact_references' => ['artifact-1'],
                'validation_references' => ['validation-1'],
            ],
        );
        $journal->save($attempt);

        self::assertSame($attempt->toArray(), $journal->load('TASK-1')?->toArray());
    }

    /**
     * A record that outlives its cleaned-up workspace pins the task to a retired
     * run/Contract revision, so every later run/resume fails STALE_RUN even after
     * the owner approved a new Contract revision.
     */
    public function testForgetRetiresTheRecordSoALaterAuthorityCanReconcile(): void
    {
        $journal = new RuntimeJournal(new RunnerLayout($this->root));
        $journal->save($this->startedAttempt(4242, 'sha256:fingerprint'));
        self::assertNotNull($journal->load('TASK-1'));

        $journal->forget('TASK-1');

        self::assertNull($journal->load('TASK-1'));
    }

    public function testForgetIsIdempotentForAnAbsentRecord(): void
    {
        $journal = new RuntimeJournal(new RunnerLayout($this->root));

        $journal->forget('TASK-DOES-NOT-EXIST');

        $this->expectNotToPerformAssertions();
    }

    public function testCancelledAttemptCannotBeOverwrittenBySameAuthoritativeAttempt(): void
    {
        $journal = new RuntimeJournal(new RunnerLayout($this->root));
        $started = $this->startedAttempt(4242, 'sha256:fingerprint');
        $journal->save($started);
        $journal->cancel($started, static fn (): bool => true);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('PROCESS_CANCELLED: provider attempt was cancelled before its result was recorded.');
        $journal->save($started);
    }

    public function testCancellationFailsWhenActiveProcessObservationChanged(): void
    {
        $journal = new RuntimeJournal(new RunnerLayout($this->root));
        $started = $this->startedAttempt(4242, 'sha256:fingerprint');
        $journal->save($started);

        $changed = $this->startedAttempt(4243, 'sha256:other');
        $journal->save($changed);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('active process observation changed before cancellation');
        $journal->cancel($started, static fn (): bool => true);
    }

    public function testCancellationPersistsBeforeReturning(): void
    {
        $journal = new RuntimeJournal(new RunnerLayout($this->root));
        $started = $this->startedAttempt(4242, 'sha256:fingerprint');
        $journal->save($started);

        $cancelled = $journal->cancel($started, static fn (): bool => true);
        $loaded = $journal->load('TASK-1');
        self::assertNotNull($loaded);

        self::assertSame(AttemptStatus::Cancelled, $cancelled->status);
        self::assertSame(AttemptStatus::Cancelled, $loaded->status);
    }

    public function testCancellationFailsWhenSignalFails(): void
    {
        $journal = new RuntimeJournal(new RunnerLayout($this->root));
        $started = $this->startedAttempt(4242, 'sha256:fingerprint');
        $journal->save($started);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('owned process no longer exists');
        $journal->cancel($started, static fn (): bool => false);
    }

    public function testCancelledAttemptMayBeReplacedOnlyByDifferentAuthoritativeAttempt(): void
    {
        $journal = new RuntimeJournal(new RunnerLayout($this->root));
        $started = $this->startedAttempt(4242, 'sha256:fingerprint');
        $journal->save($started);
        $journal->cancel($started, static fn (): bool => true);

        $next = new RuntimeAttempt(
            'TASK-1',
            'run-1',
            1,
            'sha256:plan',
            'builder',
            2,
            'codex',
            'workspace-hash',
            'submission-next',
        );
        $journal->save($next);

        $loaded = $journal->load('TASK-1');
        self::assertNotNull($loaded);
        self::assertSame(2, $loaded->attempt);
        self::assertSame(AttemptStatus::Prepared, $loaded->status);
    }

    public function testRejectsPartialWriteWithoutTreatingItAsState(): void
    {
        $layout = new RunnerLayout($this->root);
        mkdir(dirname($layout->runtime('TASK')), 0o700, true);
        file_put_contents($layout->runtime('TASK'), '{"schema_version":');

        $this->expectException(CorruptRuntimeJournal::class);
        (new RuntimeJournal($layout))->load('TASK');
    }

    public function testRoundTripsCompletionEnvelopeObservations(): void
    {
        $journal = new RuntimeJournal(new RunnerLayout($this->root));
        $attempt = new RuntimeAttempt('TASK-1', 'run-1', 1, 'sha256:plan', 'review', 1, 'codex', 'workspace-hash', 'submission-uuid', completionEnvelope: [
            'outcome' => 'pass',
            'summary' => 'fixture',
            'artifact_references' => ['src/a.php'],
            'validation_references' => [],
            'observations' => ['known limit: untested on Windows'],
            'findings' => [['id' => 'F1', 'severity' => 'WARN', 'message' => 'Budget 0 admits one target.', 'evidence' => ['src/a.php:3']]],
        ]);
        $journal->save($attempt);

        self::assertSame(['known limit: untested on Windows'], $journal->load('TASK-1')?->completionEnvelope['observations'] ?? null);
        self::assertSame([['id' => 'F1', 'severity' => 'WARN', 'message' => 'Budget 0 admits one target.', 'evidence' => ['src/a.php:3']]], $journal->load('TASK-1')?->completionEnvelope['findings'] ?? null);
    }

    /** @return iterable<string, array{mixed}> */
    public static function corruptFindings(): iterable
    {
        yield 'empty list (never written)' => [[]];
        yield 'object' => [['a' => 'b']];
        yield 'unknown severity' => [[['id' => 'F1', 'severity' => 'high', 'message' => 'm', 'evidence' => []]]];
        yield 'text entry' => [['F1 WARN m']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('corruptFindings')]
    public function testRejectsCorruptCompletionEnvelopeFindings(mixed $findings): void
    {
        $data = (new RuntimeAttempt('t', 'r', 1, 'p', 's', 1, 'h', 'w', 'i', completionEnvelope: [
            'outcome' => 'pass',
            'summary' => 'fixture',
            'artifact_references' => [],
            'validation_references' => [],
        ]))->toArray();
        self::assertIsArray($data['completion_envelope']);
        $data['completion_envelope']['findings'] = $findings;

        $this->expectException(CorruptRuntimeJournal::class);
        RuntimeAttempt::fromArray($data);
    }

    public function testRejectsAnotherSchemaVersion(): void
    {
        $data = (new RuntimeAttempt('t', 'r', 1, 'p', 's', 1, 'h', 'w', 'i'))->toArray();
        $data['schema_version'] = 1;
        unset($data['completion_envelope']);

        $this->expectException(CorruptRuntimeJournal::class);
        $this->expectExceptionMessage('Unsupported runtime journal schema.');
        RuntimeAttempt::fromArray($data);
    }

    /** @return iterable<string, array{mixed}> */
    public static function corruptObservations(): iterable
    {
        yield 'empty list (never written)' => [[]];
        yield 'object' => [['a' => 'b']];
        yield 'blank entry' => [[' ']];
        yield 'non-string entry' => [[1]];
        yield 'oversized entry' => [[str_repeat('a', \voku\AgentLoop\Execution\StageResult::MAX_OBSERVATION_BYTES + 1)]];
        yield 'too many entries' => [array_fill(0, \voku\AgentLoop\Execution\StageResult::MAX_OBSERVATIONS + 1, 'nit')];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('corruptObservations')]
    public function testRejectsCorruptCompletionEnvelopeObservations(mixed $observations): void
    {
        $data = (new RuntimeAttempt('t', 'r', 1, 'p', 's', 1, 'h', 'w', 'i', completionEnvelope: [
            'outcome' => 'pass',
            'summary' => 'fixture',
            'artifact_references' => [],
            'validation_references' => [],
        ]))->toArray();
        self::assertIsArray($data['completion_envelope']);
        $data['completion_envelope']['observations'] = $observations;

        $this->expectException(CorruptRuntimeJournal::class);
        RuntimeAttempt::fromArray($data);
    }

    public function testRefusedPersistedResultIsCancelledOnlyAfterAFreshRefusal(): void
    {
        $journal = new RuntimeJournal(new RunnerLayout($this->root));
        $persisted = new RuntimeAttempt('TASK-1', 'run-1', 1, 'sha256:plan', 'build', 1, 'codex', 'w', 'sub-1', AttemptStatus::ResultPersisted, 'c', ['submission_id' => 'sub-1']);
        $journal->save($persisted);

        $verdicts = 0;
        $abandoned = $journal->abandonRefusedResult($persisted, 'operator', 'refused', static function () use (&$verdicts): string {
            ++$verdicts;

            return 'EVIDENCE_MISMATCH: refused';
        });

        self::assertSame(1, $verdicts);
        self::assertSame(AttemptStatus::Cancelled, $abandoned->status);
        self::assertSame('refused', $abandoned->process['abandoned_reason'] ?? null);
        self::assertSame('EVIDENCE_MISMATCH: refused', $abandoned->process['abandoned_owner_refusal'] ?? null, "Loop's refusal is kept as evidence.");
        self::assertSame(['submission_id' => 'sub-1'], $journal->load('TASK-1')?->stageResult, 'The persisted result stays as evidence.');
    }

    public function testAcceptedResubmissionReconcilesInsteadOfAbandoning(): void
    {
        $journal = new RuntimeJournal(new RunnerLayout($this->root));
        $persisted = new RuntimeAttempt('TASK-1', 'run-1', 1, 'sha256:plan', 'build', 1, 'codex', 'w', 'sub-1', AttemptStatus::ResultPersisted, 'c', ['submission_id' => 'sub-1']);
        $journal->save($persisted);

        $result = $journal->abandonRefusedResult($persisted, 'operator', 'refused', static fn (): ?string => null);

        self::assertSame(AttemptStatus::ReconciledAccepted, $result->status);
        self::assertArrayNotHasKey('abandoned_by', $result->process);
    }

    /** @return iterable<string, array{AttemptStatus, array<string, mixed>|null}> */
    public static function notAbandonableAsRefusedResult(): iterable
    {
        yield 'process still started' => [AttemptStatus::ProcessStarted, null];
        yield 'already reconciled' => [AttemptStatus::ReconciledAccepted, ['submission_id' => 'sub-1']];
        yield 'persisted without result' => [AttemptStatus::ResultPersisted, null];
    }

    /** @param array<string, mixed>|null $stageResult */
    #[\PHPUnit\Framework\Attributes\DataProvider('notAbandonableAsRefusedResult')]
    public function testRefusedResultAbandonFailsClosedWithoutAskingTheOwner(AttemptStatus $status, ?array $stageResult): void
    {
        $journal = new RuntimeJournal(new RunnerLayout($this->root));
        $attempt = new RuntimeAttempt('TASK-1', 'run-1', 1, 'sha256:plan', 'build', 1, 'codex', 'w', 'sub-1', $status, 'c', $stageResult);
        $journal->save($attempt);

        $this->expectException(\RuntimeException::class);
        $journal->abandonRefusedResult($attempt, 'operator', 'refused', static function (): string {
            self::fail('The owner must not be asked about an attempt that is not a persisted result.');
        });
    }

    public function testRefusedResultAbandonFailsClosedWhenThePersistedResultChanged(): void
    {
        $journal = new RuntimeJournal(new RunnerLayout($this->root));
        $persisted = new RuntimeAttempt('TASK-1', 'run-1', 1, 'sha256:plan', 'build', 1, 'codex', 'w', 'sub-1', AttemptStatus::ResultPersisted, 'c', ['submission_id' => 'sub-1']);
        $journal->save($persisted);
        $stale = new RuntimeAttempt('TASK-1', 'run-1', 1, 'sha256:plan', 'build', 1, 'codex', 'w', 'sub-1', AttemptStatus::ResultPersisted, 'c', ['submission_id' => 'other']);

        $this->expectExceptionMessage('STALE_RUN: persisted result changed before abandon.');
        $journal->abandonRefusedResult($stale, 'operator', 'refused', static fn (): string => 'refused');
    }

    public function testRejectsUnknownFieldsAndStatuses(): void
    {
        $attempt = new RuntimeAttempt('t', 'r', 1, 'p', 's', 1, 'h', 'w', 'i');
        $data = $attempt->toArray();
        $data['environment'] = ['TOKEN' => 'secret'];

        $this->expectException(CorruptRuntimeJournal::class);
        RuntimeAttempt::fromArray($data);
    }

    /** @param non-empty-string $fingerprint */
    private function startedAttempt(int $pid, string $fingerprint): RuntimeAttempt
    {
        return new RuntimeAttempt(
            'TASK-1',
            'run-1',
            1,
            'sha256:plan',
            'builder',
            1,
            'codex',
            'workspace-hash',
            'submission-uuid',
            AttemptStatus::ProcessStarted,
            process: [
                'pid' => $pid,
                'started_at' => '2026-08-23T20:00:00+00:00',
                'process_fingerprint' => $fingerprint,
            ],
        );
    }
}
