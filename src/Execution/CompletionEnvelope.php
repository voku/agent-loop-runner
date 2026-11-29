<?php

declare(strict_types=1);

namespace voku\AgentLoopRunner\Execution;

final readonly class CompletionEnvelope
{
    /**
     * @param non-empty-string $outcome
     * @param non-empty-string $summary
     * @param list<non-empty-string> $artifactReferences
     * @param list<non-empty-string> $validationReferences
     * @param list<non-empty-string> $observations non-blocking findings a passing review reported; agent-loop decides whether the stage may carry them
     */
    public function __construct(
        public string $outcome,
        public string $summary,
        public array $artifactReferences,
        public array $validationReferences,
        public array $observations = [],
    ) {
    }

    /**
     * The journal form. `observations` is present only when there are some, so an envelope without them keeps the
     * four-field shape that earlier Runner versions wrote and read.
     *
     * @return array{outcome: non-empty-string, summary: non-empty-string, artifact_references: list<non-empty-string>, validation_references: list<non-empty-string>, observations?: list<non-empty-string>}
     */
    public function toArray(): array
    {
        $data = [
            'outcome' => $this->outcome,
            'summary' => $this->summary,
            'artifact_references' => $this->artifactReferences,
            'validation_references' => $this->validationReferences,
        ];
        if ($this->observations !== []) {
            $data['observations'] = $this->observations;
        }

        return $data;
    }
}
