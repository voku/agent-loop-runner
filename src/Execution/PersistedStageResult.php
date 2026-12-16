<?php

declare(strict_types=1);

namespace voku\AgentLoopRunner\Execution;

use InvalidArgumentException;
use RuntimeException;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Execution\StageResult;

/**
 * Restores the StageResult that Runner journalled before submitting it, so a restart (ExecutionCoordinator) and an
 * operator abandon (RunnerControlService) resubmit exactly the persisted bytes. A malformed record fails closed.
 *
 * @internal
 */
final class PersistedStageResult
{
    /** @param array<string, mixed> $data */
    public static function restore(array $data): StageResult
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
        $artifacts = self::strings($data['artifact_references']);
        $validation = self::strings($data['validation_references']);
        $contextId = $data['context_id'] ?? null;
        if ($contextId !== null && (!is_string($contextId) || $contextId === '')) {
            throw new RuntimeException('INVALID_STAGE_RESULT: persisted context id is invalid.');
        }
        // StageResult::toArray() writes `observations` only when there are some; a result persisted before Runner
        // carried them has none.
        $observations = array_key_exists('observations', $data) ? $data['observations'] : [];
        if (!is_array($observations) || !array_is_list($observations)) {
            throw new RuntimeException('INVALID_STAGE_RESULT: persisted observations are invalid.');
        }
        // `findings` likewise, decoded by agent-loop's own rules; a malformed one fails closed.
        $findings = array_key_exists('findings', $data) ? $data['findings'] : [];
        if (!is_array($findings) || !array_is_list($findings)) {
            throw new RuntimeException('INVALID_STAGE_RESULT: persisted findings are invalid.');
        }
        try {
            $findings = array_map(StageResult::findingFromArray(...), $findings);
        } catch (InvalidArgumentException $exception) {
            throw new RuntimeException('INVALID_STAGE_RESULT: persisted findings are invalid.', 0, $exception);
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
            observations: self::strings($observations),
            findings: $findings,
        );
    }

    /**
     * @param array<mixed> $values
     * @return list<non-empty-string>
     */
    private static function strings(array $values): array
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
}
