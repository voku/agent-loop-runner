<?php

declare(strict_types=1);

namespace voku\AgentLoopRunner\Tests\Unit\Execution;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentRecallCompiler\Review\BlindSpotFinding;
use voku\AgentRecallCompiler\Review\ReviewSeverity;
use RuntimeException;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Execution\StageResult;
use voku\AgentLoopRunner\Execution\PersistedStageResult;

/**
 * agent-loop refuses a resubmitted submission id whose content differs from the accepted one. Restoring a journalled
 * result must therefore reproduce it exactly, or a restart (or `abandon`) would turn an accepted result into a
 * "conflicting duplicate" refusal.
 */
final class PersistedStageResultTest extends TestCase
{
    /** @return iterable<string, array{StageResult}> */
    public static function results(): iterable
    {
        yield 'minimal' => [new StageResult('sub-1', 'TASK', 'run-1', 1, 'sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'build', 1, StageOutcome::COMPLETED, 'cand', [], [], 'done')];
        yield 'full' => [new StageResult(
            'sub-2',
            'TASK',
            'run-1',
            3,
            'sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            'review',
            2,
            StageOutcome::PASS,
            'git-tree-v1:abc:def',
            ['execution-evidence:sha256:a', 'execution-evidence:sha256:b'],
            ['execution-evidence:sha256:c'],
            '  reviewed — ✓ ',
            'runner-context:sha256:ctx',
            observations: ['known limit: no Windows test', 'nit: rename $x'],
            findings: [new BlindSpotFinding('F1', ReviewSeverity::WARN, 'Budget 0 admits one target.', ['src/a.php:3'])],
        )];
    }

    #[DataProvider('results')]
    public function testRestoreRoundTripsTheJournalFormExactly(StageResult $result): void
    {
        $decoded = json_decode(json_encode($result->toArray(), JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $persisted = [];
        foreach ($decoded as $key => $value) {
            self::assertIsString($key);
            $persisted[$key] = $value;
        }

        self::assertSame($result->toArray(), PersistedStageResult::restore($persisted)->toArray());
    }

    public function testExplicitNullObservationsAreRefused(): void
    {
        $data = (new StageResult('sub-1', 'TASK', 'run-1', 1, 'sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'build', 1, StageOutcome::COMPLETED, 'cand', [], [], 'done'))->toArray();
        $data['observations'] = null;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('INVALID_STAGE_RESULT: persisted observations are invalid.');
        PersistedStageResult::restore($data);
    }
}
