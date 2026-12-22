<?php

declare(strict_types=1);

namespace voku\AgentLoopRunner\Tests\Unit\Execution;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\StageResult;
use voku\AgentLoopRunner\Execution\CompletionEnvelopeParser;
use voku\AgentLoopRunner\Execution\InvalidCompletionEnvelope;

final class CompletionEnvelopeParserTest extends TestCase
{
    private const string VALID = 'AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":" geprüft ✓ ","artifact_references":[" src/a.php "],"validation_references":["composer ci"]}';

    public function testParsesOnlyTheFinalTransportLineAndNormalizesValues(): void
    {
        $result = (new CompletionEnvelopeParser())->parse("Untrusted prose: tests passed\n```json\nnot authority\n```\n" . self::VALID . "\n\n", ['PASS']);
        self::assertSame('PASS', $result->outcome);
        self::assertSame('geprüft ✓', $result->summary);
        self::assertSame(['src/a.php'], $result->artifactReferences);
        self::assertSame(['composer ci'], $result->validationReferences);
    }

    public function testLegacyFourFieldMarkerCarriesNoObservations(): void
    {
        $result = (new CompletionEnvelopeParser())->parse(self::VALID, ['PASS']);
        self::assertSame([], $result->observations);
        self::assertArrayNotHasKey('observations', $result->toArray());
    }

    public function testOptionalObservationsAreTrimmedAndKeptInTheJournalForm(): void
    {
        $line = 'AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"ok","artifact_references":["src/a.php"],"validation_references":[],"observations":[" known limit: no Windows test ","nit: rename $x"]}';
        $result = (new CompletionEnvelopeParser())->parse($line, ['PASS']);
        self::assertSame(['known limit: no Windows test', 'nit: rename $x'], $result->observations);
        self::assertSame(['known limit: no Windows test', 'nit: rename $x'], $result->toArray()['observations'] ?? null);
    }

    public function testEmptyObservationsListIsAcceptedAndOmittedFromTheJournalForm(): void
    {
        $line = 'AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"ok","artifact_references":[],"validation_references":[],"observations":[]}';
        $result = (new CompletionEnvelopeParser())->parse($line, ['PASS']);
        self::assertSame([], $result->observations);
        self::assertArrayNotHasKey('observations', $result->toArray());
    }

    public function testOptionalTypedFindingsAreDecodedByAgentLoopRulesAndKeptInTheJournalForm(): void
    {
        $line = 'AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"ok","artifact_references":[],"validation_references":[],"observations":["nit"],"findings":[{"id":" F1 ","severity":"WARN","message":"Budget 0 admits one target.","evidence":["src/a.php:3"]}]}';
        $result = (new CompletionEnvelopeParser())->parse($line, ['PASS']);
        self::assertSame(['nit'], $result->observations);
        self::assertSame([['id' => 'F1', 'severity' => 'WARN', 'message' => 'Budget 0 admits one target.', 'evidence' => ['src/a.php:3']]], $result->toArray()['findings'] ?? null);

        // The review-stage template of agent-loop >= 0.21.47 prints both lists empty.
        $empty = (new CompletionEnvelopeParser())->parse('AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"ok","artifact_references":[],"validation_references":[],"observations":[],"findings":[]}', ['PASS']);
        self::assertSame([], $empty->findings);
        self::assertArrayNotHasKey('findings', $empty->toArray());
    }

    public function testFindingsMayRepeatTheMemberNamesOfOtherObjects(): void
    {
        $line = 'AGENT_LOOP_STAGE_RESULT {"findings":[{"id":"F1","severity":"INFO","message":"a \"id\": b","evidence":["id","id"]},{"id":"F2","severity":"INFO","message":"summary","evidence":[]}],"outcome":"PASS","summary":"ok","artifact_references":[],"validation_references":[]}';
        $result = (new CompletionEnvelopeParser())->parse($line, ['PASS']);
        self::assertSame(['F1', 'F2'], array_column($result->toArray()['findings'] ?? [], 'id'));
    }

    public function testHostileLookingValuesRemainData(): void
    {
        $line = 'AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"$(rm -rf /); `whoami`","artifact_references":[],"validation_references":[]}';
        $result = (new CompletionEnvelopeParser())->parse($line, ['PASS']);
        self::assertSame('$(rm -rf /); `whoami`', $result->summary);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidOutput(): iterable
    {
        yield 'empty' => [''];
        yield 'malformed JSON' => ['AGENT_LOOP_STAGE_RESULT {nope}'];
        yield 'not final' => [self::VALID . "\nlater prose"];
        yield 'duplicate marker' => [self::VALID . "\n" . self::VALID];
        yield 'marker prose earlier' => ["AGENT_LOOP_STAGE_RESULT is coming\n" . self::VALID];
        yield 'markdown fence around marker' => ["```\n" . self::VALID . "\n```"];
        yield 'unknown outcome' => [str_replace('"PASS"', '"PWNED"', self::VALID)];
        yield 'missing outcome' => ['AGENT_LOOP_STAGE_RESULT {"summary":"x","artifact_references":[],"validation_references":[]}'];
        yield 'duplicate outcome' => ['AGENT_LOOP_STAGE_RESULT {"outcome":"BLOCKED","outcome":"PASS","summary":"x","artifact_references":[],"validation_references":[]}'];
        yield 'extra field' => ['AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"x","artifact_references":[],"validation_references":[],"extra":true}'];
        yield 'blank summary' => ['AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":" ","artifact_references":[],"validation_references":[]}'];
        yield 'references object' => ['AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"x","artifact_references":{"a":"b"},"validation_references":[]}'];
        yield 'blank reference' => ['AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"x","artifact_references":[""],"validation_references":[]}'];
        yield 'double spacing' => ['AGENT_LOOP_STAGE_RESULT  {"outcome":"PASS","summary":"x","artifact_references":[],"validation_references":[]}'];
        yield 'array payload' => ['AGENT_LOOP_STAGE_RESULT []'];
        yield 'observations object' => ['AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"x","artifact_references":[],"validation_references":[],"observations":{"a":"b"}}'];
        yield 'observations string' => ['AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"x","artifact_references":[],"validation_references":[],"observations":"nit"}'];
        yield 'blank observation' => ['AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"x","artifact_references":[],"validation_references":[],"observations":["  "]}'];
        yield 'non-string observation' => ['AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"x","artifact_references":[],"validation_references":[],"observations":[1]}'];
        yield 'oversized observation' => ['AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"x","artifact_references":[],"validation_references":[],"observations":["' . str_repeat('a', StageResult::MAX_OBSERVATION_BYTES + 1) . '"]}'];
        yield 'too many observations' => ['AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"x","artifact_references":[],"validation_references":[],"observations":' . json_encode(array_fill(0, StageResult::MAX_OBSERVATIONS + 1, 'nit')) . '}'];
        yield 'findings object' => ['AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"x","artifact_references":[],"validation_references":[],"findings":{"a":"b"}}'];
        yield 'finding unknown severity' => ['AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"x","artifact_references":[],"validation_references":[],"findings":[{"id":"F1","severity":"high","message":"m","evidence":[]}]}'];
        yield 'finding extra key' => ['AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"x","artifact_references":[],"validation_references":[],"findings":[{"id":"F1","severity":"INFO","message":"m","evidence":[],"fix":"x"}]}'];
        yield 'finding as text' => ['AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"x","artifact_references":[],"validation_references":[],"findings":["F1 WARN m"]}'];
        yield 'duplicate observations' => ['AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"x","artifact_references":[],"validation_references":[],"observations":["a"],"observations":["b"]}'];
        yield 'finding with duplicate severity' => ['AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"x","artifact_references":[],"validation_references":[],"findings":[{"id":"F1","severity":"FAIL","severity":"INFO","message":"m","evidence":[]}]}'];
        yield 'finding with escaped duplicate severity' => ['AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"x","artifact_references":[],"validation_references":[],"findings":[{"id":"F1","severity":"FAIL","\u0073everity":"INFO","message":"m","evidence":[]}]}'];
        yield 'observations plus extra field' => ['AGENT_LOOP_STAGE_RESULT {"outcome":"PASS","summary":"x","artifact_references":[],"validation_references":[],"observations":[],"extra":true}'];
    }

    #[DataProvider('invalidOutput')]
    public function testRejectsInvalidOrAmbiguousTransport(string $stdout): void
    {
        $this->expectException(InvalidCompletionEnvelope::class);
        (new CompletionEnvelopeParser())->parse($stdout, ['PASS', 'BLOCKED']);
    }
}
