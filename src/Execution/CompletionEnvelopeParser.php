<?php

declare(strict_types=1);

namespace voku\AgentLoopRunner\Execution;

use InvalidArgumentException;
use JsonException;
use voku\AgentLoop\Execution\StageResult;
use voku\AgentRecallCompiler\Review\BlindSpotFinding;

final readonly class CompletionEnvelopeParser
{
    public const string DEFAULT_MARKER = 'AGENT_LOOP_STAGE_RESULT';
    private const int MAX_SUMMARY_BYTES = 4_000;
    private const int MAX_REFERENCE_BYTES = 1_000;
    private const int MAX_REFERENCES = 100;

    /**
     * @param non-empty-list<non-empty-string> $acceptedOutcomes
     * @param non-empty-string $marker
     */
    public function parse(string $stdout, array $acceptedOutcomes, string $marker = self::DEFAULT_MARKER): CompletionEnvelope
    {
        $lines = preg_split('/\R/u', $stdout);
        if ($lines === false) {
            throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: stdout is not valid line-oriented UTF-8.');
        }
        $nonEmpty = [];
        foreach ($lines as $line) {
            if (trim($line) !== '') {
                $nonEmpty[] = $line;
            }
        }
        if ($nonEmpty === []) {
            throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: stdout has no completion envelope.');
        }

        $prefix = $marker . ' ';
        $markerLines = array_values(array_filter(
            $nonEmpty,
            static fn (string $line): bool => str_starts_with($line, $marker),
        ));
        if (count($markerLines) !== 1 || !str_starts_with($nonEmpty[array_key_last($nonEmpty)], $prefix)) {
            throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: exactly one marker must be the final non-empty stdout line.');
        }
        $line = $nonEmpty[array_key_last($nonEmpty)];
        if (!str_starts_with($line, $prefix) || str_starts_with($line, $prefix . ' ')) {
            throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: completion marker syntax is invalid.');
        }
        $json = substr($line, strlen($prefix));
        try {
            $payload = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: malformed completion JSON.', 0, $exception);
        }
        if (!is_array($payload) || array_is_list($payload)) {
            throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: completion payload must be one JSON object.');
        }
        $this->assertUniqueMembers($json);
        $expectedKeys = ['artifact_references', 'outcome', 'summary', 'validation_references'];
        $keys = array_keys($payload);
        sort($keys);
        // `observations` and `findings` are optional, so a marker written to the original four-field protocol still parses.
        $optional = array_values(array_diff($keys, $expectedKeys));
        if (array_values(array_intersect($keys, $expectedKeys)) !== $expectedKeys
            || array_diff($optional, ['findings', 'observations']) !== []) {
            throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: completion payload fields do not match the protocol.');
        }

        $outcome = $payload['outcome'];
        if (!is_string($outcome) || $outcome === '' || !in_array($outcome, $acceptedOutcomes, true)) {
            throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: outcome is missing or not accepted for this stage.');
        }
        $summary = $payload['summary'];
        if (!is_string($summary)) {
            throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: summary must be a string.');
        }
        $summary = trim($summary);
        if ($summary === '' || strlen($summary) > self::MAX_SUMMARY_BYTES) {
            throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: summary must be non-empty and bounded.');
        }

        return new CompletionEnvelope(
            $outcome,
            $summary,
            $this->references($payload['artifact_references'], 'artifact_references'),
            $this->references($payload['validation_references'], 'validation_references'),
            array_key_exists('observations', $payload) ? $this->observations($payload['observations']) : [],
            array_key_exists('findings', $payload) ? $this->findings($payload['findings']) : [],
        );
    }

    /**
     * Each entry is one typed review finding, decoded by agent-loop's own StageResult rules. Whether this stage and
     * outcome may carry findings is agent-loop's decision when it accepts the result, not the parser's.
     *
     * @return list<BlindSpotFinding>
     */
    private function findings(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > StageResult::MAX_FINDINGS) {
            throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: findings must be a bounded list.');
        }
        $findings = [];
        foreach ($value as $finding) {
            try {
                $findings[] = StageResult::findingFromArray($finding);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: ' . $exception->getMessage(), 0, $exception);
            }
        }

        return $findings;
    }

    /**
     * Bounded by agent-loop's own StageResult limits. Whether this stage may carry observations at all (a passing
     * review) is agent-loop's decision when it accepts the result, not the parser's.
     *
     * @return list<non-empty-string>
     */
    private function observations(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > StageResult::MAX_OBSERVATIONS) {
            throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: observations must be a bounded list.');
        }
        $observations = [];
        foreach ($value as $observation) {
            if (!is_string($observation)) {
                throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: observations entries must be strings.');
            }
            $observation = trim($observation);
            if ($observation === '' || strlen($observation) > StageResult::MAX_OBSERVATION_BYTES) {
                throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: observations entries must be non-empty and bounded.');
            }
            $observations[] = $observation;
        }

        return $observations;
    }

    private function assertUniqueMembers(string $json): void
    {
        $depth = 0;
        $length = strlen($json);
        /** @var array<int, array<string, true>> $seen member names of the open object at each depth */
        $seen = [];

        for ($index = 0; $index < $length; ++$index) {
            $character = $json[$index];
            if ($character === '"') {
                $start = $index;
                $escaped = false;
                for (++$index; $index < $length; ++$index) {
                    $character = $json[$index];
                    if ($escaped) {
                        $escaped = false;
                        continue;
                    }
                    if ($character === '\\') {
                        $escaped = true;
                        continue;
                    }
                    if ($character === '"') {
                        break;
                    }
                }
                $next = $index + 1;
                while ($next < $length && str_contains(" \t\r\n", $json[$next])) {
                    ++$next;
                }
                if ($next >= $length || $json[$next] !== ':') {
                    continue;
                }
                $encodedKey = substr($json, $start, $index - $start + 1);
                try {
                    $key = json_decode($encodedKey, true, 2, JSON_THROW_ON_ERROR);
                } catch (JsonException $exception) {
                    throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: malformed completion JSON.', 0, $exception);
                }
                if (!is_string($key)) {
                    throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: completion object member name is invalid.');
                }
                $identity = base64_encode($key);
                if (isset($seen[$depth][$identity])) {
                    throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: duplicate ' . ($depth === 1 ? 'top-level' : 'nested') . ' completion object member.');
                }
                $seen[$depth][$identity] = true;
                continue;
            }
            if ($character === '{' || $character === '[') {
                ++$depth;
                $seen[$depth] = [];
            } elseif ($character === '}' || $character === ']') {
                --$depth;
            }
        }
    }

    /** @return list<non-empty-string> */
    private function references(mixed $value, string $field): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > self::MAX_REFERENCES) {
            throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: ' . $field . ' must be a bounded list.');
        }
        $references = [];
        foreach ($value as $reference) {
            if (!is_string($reference)) {
                throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: ' . $field . ' entries must be strings.');
            }
            $reference = trim($reference);
            if ($reference === '' || strlen($reference) > self::MAX_REFERENCE_BYTES) {
                throw new InvalidCompletionEnvelope('INVALID_STAGE_RESULT: ' . $field . ' entries must be non-empty and bounded.');
            }
            $references[] = $reference;
        }

        return $references;
    }
}
