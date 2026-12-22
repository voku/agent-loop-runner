<?php

declare(strict_types=1);

namespace voku\AgentLoopRunner\Tests\Integration\Execution;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoopRunner\Application\AttentionResumeWatcher;
use voku\AgentLoopRunner\Execution\WaitingForAttention;
use voku\AgentRecallCompiler\CompileRequest;
use voku\AgentRecallCompiler\CompileResult;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Workflow\WorkflowLearningRecorder;
use voku\AgentLearning\RunLearningDecisionStatus;
use voku\AgentLoop\Workflow\ExecutionContractStore;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentLoop\Workflow\WorkflowAttentionCommand;
use voku\AgentLoopRunner\Config\RunnerConfig;
use voku\AgentLoopRunner\Diagnostics\DiagnosticLogStore;
use voku\AgentLoopRunner\Execution\AgentLoopExecutionGateway;
use voku\AgentLoopRunner\Application\ExitCode;
use voku\AgentLoopRunner\Application\RunnerControlService;
use voku\AgentLoopRunner\Execution\CompletionEnvelopeParser;
use voku\AgentLoopRunner\Execution\CoordinatorHook;
use voku\AgentLoopRunner\Execution\ExecutionCoordinator;
use voku\AgentLoopRunner\Git\GitCommand;
use voku\AgentLoopRunner\Host\CodexHostAdapter;
use voku\AgentLoopRunner\Host\HostAdapter;
use voku\AgentLoopRunner\Host\HostAvailability;
use voku\AgentLoopRunner\Host\HostExecutionRequest;
use voku\AgentLoopRunner\Host\HostExecutionResult;
use voku\AgentLoopRunner\Process\ForegroundProcessSupervisor;
use voku\AgentLoopRunner\Process\ProcessResult;
use voku\AgentLoopRunner\Process\ProcessSupervisor;
use voku\AgentLoopRunner\RunnerLayout;
use voku\AgentLoopRunner\Runtime\AttemptStatus;
use voku\AgentLoopRunner\Runtime\RuntimeJournal;
use voku\AgentLoopRunner\Workspace\GitWorktreeService;
use voku\AgentLoopRunner\Workspace\RunWorkspaceManager;
use voku\AgentLoopRunner\Workspace\WorkspaceCandidateHasher;

final class AgentLoopGatewayEndToEndTest extends TestCase
{
    private string $root;
    private string $base;
    private string $originalSource;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/runner-real-gateway-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        mkdir($this->root . '/src', 0o775, true);
        $this->originalSource = '<?php final class Foo {}';
        file_put_contents($this->root . '/src/Foo.php', $this->originalSource);
        $this->git(['init', '-q']);
        $this->git(['config', 'user.email', 'x@y.test']);
        $this->git(['config', 'user.name', 'X']);
        $this->git(['add', '.']);
        $this->git(['commit', '-qm', 'base']);
        $this->base = trim($this->git(['rev-parse', 'HEAD']));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** @return iterable<string, array{non-empty-string, int}> */
    public static function profiles(): iterable
    {
        yield 'surgical' => ['surgical', 3];
        yield 'standard' => ['standard', 4];
        yield 'hardened' => ['hardened', 7];
    }

    #[DataProvider('profiles')]
    public function testProfilesUsePublicTypedGatewayEndToEnd(string $profile, int $agentStages): void
    {
        ob_start();
        self::assertSame(0, (new WorkflowPlanCommand($this->root))->run([
            'TASK-1',
            '--by', 'owner',
            '--file', 'src/Foo.php',
            '--goal', 'Prove runner orchestration.',
            '--validation', 'php -l src/Foo.php',
            '--base-commit', $this->base,
        ]));
        self::assertSame(0, (new WorkflowApproveCommand($this->root))->run([
            'TASK-1',
            '--revision', (string) (new TaskContractStore($this->root))->load('TASK-1')->revision,
            '--by', 'owner',
        ]));
        self::assertSame(0, (new WorkflowExecutionProfileCommand($this->root))->run([
            'TASK-1',
            '--profile', $profile,
            '--by', 'owner',
        ]));
        ob_end_clean();

        ob_start();
        $exit = (new HostFrontDoorCommand(
            $this->root,
            function (CompileRequest $request): CompileResult {
                $directory = $request->outputDirectory;
                mkdir($directory, 0o775, true);
                file_put_contents($directory . '/meta.json', json_encode([
                    'schema_version' => '1.0',
                    'task_id' => 'TASK-1',
                    'compilation_id' => 'fixture',
                    'selected_guidance' => [],
                    'selected_constraints' => [],
                    'output_hashes' => [],
                ], JSON_THROW_ON_ERROR));
                file_put_contents($directory . '/system.md', "# Recall\nStay governed.\n");

                return new CompileResult($directory, 'fixture', str_repeat('a', 64));
            },
        ))->run('enter', ['TASK-1', '--format=json']);
        ob_end_clean();
        self::assertSame(0, $exit);

        $host = new OutcomeHost();
        $projection = $this->coordinator($host)->run('TASK-1');
        self::assertTrue($projection->complete());
        self::assertSame($agentStages, $host->executions);
        self::assertSame($agentStages, $host->environmentBoundExecutions);
        self::assertSame($profile, $projection->profile->value);
        self::assertMatchesRegularExpression('/^git-tree-v1:' . preg_quote($this->base, '/') . ':[0-9a-f]{40,64}$/', $projection->candidateRevision);
        self::assertSame($this->originalSource, file_get_contents($this->root . '/src/Foo.php'), 'Runner work must not mutate the user checkout.');
        self::assertSame('', $this->git(['diff', '--cached', '--name-only']), 'Runner work must not mutate the user index.');
        self::assertSame('', $this->git(['status', '--porcelain', '--untracked-files=no']), 'Tracked user checkout state must remain clean.');
    }

    public function testPassingReviewObservationFromTheMarkerReachesTheLearningDisposition(): void
    {
        $this->enterApprovedTask('standard');
        $observation = 'known limit: Foo has no test for a missing constant';
        $blindspot = 'follow-up: Foo::BUILT is not documented';

        $projection = $this->coordinator(new ObservationHost([
            'correctness-review' => [$observation],
            'blindspot-review' => [$blindspot],
        ]))->run('TASK-1');

        self::assertTrue($projection->complete());
        $run = (new GovernedRunStore($this->root))->find('TASK-1');
        self::assertNotNull($run);
        $recorded = (new WorkflowLearningRecorder($this->root))->reviewObservations($run);
        self::assertSame([$observation, $blindspot], $recorded, 'Loop must hold every reviewer observation that Runner transported.');

        // The Learning disposition at finish refuses to close it as no_durable_learning ...
        try {
            WorkflowLearningRecorder::assertObservationsDispositioned(RunLearningDecisionStatus::NO_DURABLE_LEARNING, $recorded, $run->runId, null);
            self::fail('no_durable_learning must be refused while a review observation is undispositioned.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString($observation, $exception->getMessage());
        }
        // ... and accepts it once it is routed to a follow-up or Findings, or closed with a stated reason.
        WorkflowLearningRecorder::assertObservationsDispositioned(RunLearningDecisionStatus::FOLLOW_UP_REQUIRED, $recorded, $run->runId, null);
        WorkflowLearningRecorder::assertObservationsDispositioned(RunLearningDecisionStatus::NO_DURABLE_LEARNING, $recorded, $run->runId, 'The observations repeat an already tracked follow-up.');
    }

    public function testObservationOnANonReviewStageIsRefusedByLoopNotSilentlyDropped(): void
    {
        $this->enterApprovedTask('standard');

        try {
            $this->coordinator(new ObservationHost(['builder' => ['the builder has an opinion']]))->run('TASK-1');
            self::fail('Loop must refuse observations on a non-review stage.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('only review stages may record observations', $exception->getMessage());
        }
        $state = (new ExecutionStateStore($this->root))->find('TASK-1');
        self::assertNotNull($state);
        self::assertSame([], $state->reviewObservations());
    }

    public function testAResultLoopKeepsRefusingCanBeAbandonedAfterAFreshRefusal(): void
    {
        $this->enterApprovedTask('standard');
        $coordinator = $this->coordinator(new ObservationHost(['builder' => ['the builder has an opinion']]));
        try {
            $coordinator->run('TASK-1');
            self::fail('Loop must refuse observations on a non-review stage.');
        } catch (\RuntimeException) {
        }
        $journal = new RuntimeJournal(new RunnerLayout($this->root));
        self::assertSame(AttemptStatus::ResultPersisted, $journal->load('TASK-1')?->status);
        try {
            $coordinator->resume('TASK-1');
            self::fail('Resume replays the persisted result and Loop refuses it again.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('only review stages may record observations', $exception->getMessage());
        }

        $abandoned = (new RunnerControlService($this->root, executionGateway: new ExecutionGateway($this->root)))
            ->abandon('TASK-1', 'operator', 'Builder emitted observations; Loop refuses the result.');

        self::assertSame(AttemptStatus::Cancelled, $abandoned->status);
        self::assertSame('operator', $abandoned->process['abandoned_by'] ?? null);
        self::assertSame(AttemptStatus::Cancelled, (new RuntimeJournal(new RunnerLayout($this->root)))->load('TASK-1')?->status);
        self::assertSame('build', (new ExecutionGateway($this->root))->projection('TASK-1')->currentStageId, 'Abandon decides nothing for Loop.');

        // The documented operator exit: resume still refuses, cleanup refuses the dirty worktree until the
        // operator discards it, then cleanup and a fresh run complete the Run.
        $stateBefore = file_get_contents($this->root . '/.agent-loop/runs/TASK-1/execution-state.json');
        self::assertIsString($stateBefore);
        try {
            $coordinator->resume('TASK-1');
            self::fail('Resume must refuse a cancelled attempt.');
        } catch (\RuntimeException $exception) {
            self::assertStringStartsWith('PROCESS_CANCELLED:', $exception->getMessage());
            self::assertStringNotContainsString('only review stages', $exception->getMessage(), 'The retained result must not be resubmitted.');
        }
        self::assertSame($stateBefore, file_get_contents($this->root . '/.agent-loop/runs/TASK-1/execution-state.json'), 'Loop state is untouched by resume after cancellation.');
        $controls = new RunnerControlService($this->root, executionGateway: new ExecutionGateway($this->root));
        try {
            $controls->cleanup('TASK-1');
            self::fail('Cleanup must refuse the dirty Run worktree.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Refusing to remove dirty Run workspace', $exception->getMessage());
        }
        $worktree = (new RunnerLayout($this->root))->worktree('TASK-1', $abandoned->runId);
        exec('git -C ' . escapeshellarg($worktree) . ' checkout -q -- . && git -C ' . escapeshellarg($worktree) . ' clean -qfd', $output, $exit);
        self::assertSame(0, $exit);
        $controls->cleanup('TASK-1');

        self::assertTrue($this->coordinator(new OutcomeHost())->run('TASK-1')->complete());
    }

    public function testAnOperationalSubmissionFailureNeverCancelsThePersistedResult(): void
    {
        $this->enterApprovedTask('standard');
        try {
            $this->coordinator(new ObservationHost(['builder' => ['the builder has an opinion']]))->run('TASK-1');
            self::fail('Loop must refuse observations on a non-review stage.');
        } catch (\RuntimeException) {
        }
        $journal = new RuntimeJournal(new RunnerLayout($this->root));
        $before = $journal->load('TASK-1');
        self::assertSame(AttemptStatus::ResultPersisted, $before?->status);

        $failingSubmit = new OperationalSubmitFailureGateway(new AgentLoopExecutionGateway(new ExecutionGateway($this->root)));
        try {
            (new RunnerControlService($this->root, executionGateway: new ExecutionGateway($this->root), gatewayPort: $failingSubmit))
                ->abandon('TASK-1', 'operator', 'Trying to abandon during an outage.');
            self::fail('An operational failure is not an owner refusal; abandon must not succeed.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Unable to write execution state.', $exception->getMessage());
        }

        self::assertSame(1, $failingSubmit->submissions, 'The resubmission was attempted once.');
        $after = (new RuntimeJournal(new RunnerLayout($this->root)))->load('TASK-1');
        self::assertNotNull($after);
        self::assertSame(AttemptStatus::ResultPersisted, $after->status, 'No cancellation is recorded for an operational error.');
        self::assertSame($before->toArray(), $after->toArray(), 'The persisted result and its journal record are untouched.');
    }

    public function testAbandonNeverDiscardsAResultLoopStillAccepts(): void
    {
        $this->enterApprovedTask('standard');
        try {
            $this->coordinator(new ObservationHost([]), new ThrowAtBoundaryHook('after_result_persisted'))->run('TASK-1');
            self::fail('Expected the injected crash.');
        } catch (InjectedBoundaryCrash) {
        }
        $journal = new RuntimeJournal(new RunnerLayout($this->root));
        self::assertSame(AttemptStatus::ResultPersisted, $journal->load('TASK-1')?->status);
        $stageBefore = (new ExecutionGateway($this->root))->projection('TASK-1')->currentStageId;

        $result = (new RunnerControlService($this->root, executionGateway: new ExecutionGateway($this->root)))
            ->abandon('TASK-1', 'operator', 'Trying to abandon a valid result.');

        self::assertSame(AttemptStatus::ReconciledAccepted, $result->status, 'An accepted resubmission reconciles; nothing is abandoned.');
        self::assertArrayNotHasKey('abandoned_by', $result->process);
        self::assertNotSame($stageBefore, (new ExecutionGateway($this->root))->projection('TASK-1')->currentStageId);
    }

    /**
     * The whole #1120 path on released owners: the review prompt offers the marker field, a reviewer's observation
     * survives a crash and restart, and agent-loop's real finish refuses no_durable_learning until it is dispositioned.
     */
    public function testRunnerDrivenReviewObservationIsDispositionedByFinishAfterARestart(): void
    {
        $this->enterApprovedTask('standard', realRecall: true);
        $observation = 'known limit: Foo::BUILT has no test';
        $host = new ObservationHost(['correctness-review' => [$observation]]);
        try {
            // The third persisted agent result is correctness-review (after investigate and build).
            $this->coordinator($host, new ThrowAtBoundaryHook('after_result_persisted', 3))->run('TASK-1');
            self::fail('Expected the injected crash in the correctness review.');
        } catch (InjectedBoundaryCrash) {
        }
        $projection = $this->coordinator($host)->resume('TASK-1');
        self::assertTrue($projection->complete());
        self::assertStringContainsString(',"validation_references":[],"observations":[],"findings":[]}', $host->prompts['correctness-review'] ?? '', 'The released review prompt offers the marker fields.');
        self::assertStringNotContainsString('"observations"', $host->prompts['builder'] ?? 'missing', 'A non-review stage is not offered the field.');

        $this->adoptCandidate($projection->runId);
        $this->finish(['TASK-1', '--reviewed-report-sha256', $this->reviewedReportSha256(), '--by', 'owner', '--format=json']);

        $refused = $this->finish(['TASK-1', '--learning', 'no_durable_learning', '--by', 'owner', '--format=json'], expectSuccess: false);
        self::assertStringContainsString($observation, json_encode($refused, JSON_THROW_ON_ERROR), 'finish names the undispositioned observation.');
        self::assertNotTrue($refused['complete'] ?? null);

        $closed = $this->finish(['TASK-1', '--learning', 'follow_up_required', '--follow-up-ref', 'https://github.com/voku/agent-loop/issues/1120', '--by', 'owner', '--format=json']);
        self::assertTrue($closed['complete'] ?? null, 'Routing the observation to a follow-up lets finish close the Run.');
    }

    public function testWithoutAnObservationTheSameRunClosesAsNoDurableLearning(): void
    {
        $this->enterApprovedTask('standard', realRecall: true);
        $projection = $this->coordinator(new ObservationHost([]))->run('TASK-1');
        self::assertTrue($projection->complete());

        $this->adoptCandidate($projection->runId);
        $this->finish(['TASK-1', '--reviewed-report-sha256', $this->reviewedReportSha256(), '--by', 'owner', '--format=json']);

        $closed = $this->finish(['TASK-1', '--learning', 'no_durable_learning', '--by', 'owner', '--format=json']);
        self::assertTrue($closed['complete'] ?? null, 'The refusal above is caused by the observation, not by Runner-driven execution.');
    }

    public function testRealLoopAttentionCanResumeWithoutSecondManualRunnerCommand(): void
    {
        $taskId = 'TASK-HUMAN-RESUME';
        ob_start();
        try {
            self::assertSame(0, (new WorkflowPlanCommand($this->root))->run([
                $taskId, '--by', 'owner', '--file', 'src/Foo.php',
                '--goal', 'Verify resumed execution after an actual external Attention.',
                '--validation', 'php -l src/Foo.php',
                '--base-commit', $this->base,
            ]));
            self::assertSame(0, (new WorkflowApproveCommand($this->root))->run([
                $taskId,
                '--revision', (string) (new TaskContractStore($this->root))->load($taskId)->revision,
                '--by', 'owner',
            ]));
            self::assertSame(0, (new WorkflowExecutionProfileCommand($this->root))->run([
                $taskId, '--profile', 'surgical', '--by', 'owner',
            ]));
        } finally {
            ob_end_clean();
        }

        ob_start();
        try {
            $exit = (new HostFrontDoorCommand(
                $this->root,
                static function (CompileRequest $request): CompileResult {
                    mkdir($request->outputDirectory, 0o775, true);
                    file_put_contents($request->outputDirectory . '/meta.json', json_encode([
                        'schema_version' => '1.0',
                        'task_id' => 'TASK-HUMAN-RESUME',
                        'compilation_id' => 'attention-fixture',
                        'selected_guidance' => [],
                        'selected_constraints' => [],
                        'output_hashes' => [],
                    ], JSON_THROW_ON_ERROR));
                    file_put_contents($request->outputDirectory . '/system.md', "# Recall\nStay governed.\n");

                    return new CompileResult($request->outputDirectory, 'attention-fixture', str_repeat('a', 64));
                },
            ))->run('enter', [$taskId, '--format=json']);
        } finally {
            ob_end_clean();
        }
        self::assertSame(0, $exit);

        $host = new AttentionTwiceHost();
        $coordinator = $this->coordinator($host);
        $snapshot = null;
        try {
            $coordinator->run($taskId);
            self::fail('The first external stage must require a real Loop-owned Attention.');
        } catch (WaitingForAttention $pending) {
            $snapshot = $pending->projection;
        }

        self::assertNotNull($snapshot->attention);
        self::assertSame('investigate', $snapshot->currentStageId);
        self::assertSame(1, $host->attentionRequests);

        $resolvedBoundaries = 0;
        $watcher = new AttentionResumeWatcher(
            fn (string $id): \voku\AgentLoop\Execution\ExecutionProjection => (new ExecutionGateway($this->root))->projection($id),
            static fn (string $id, \voku\AgentLoop\Execution\ExecutionProjection $accepted): \voku\AgentLoop\Execution\ExecutionProjection => $coordinator->resumeExpected($id, $accepted),
            function (int $seconds) use ($taskId, $host, &$resolvedBoundaries): void {
                $pending = (new ExecutionGateway($this->root))->projection($taskId);
                self::assertNotNull($pending->attention, 'Runner must wait while Loop still owns Attention.');
                self::assertSame($resolvedBoundaries + 1, $host->attentionRequests);
                ob_start();
                try {
                    $resolutionExit = (new WorkflowAttentionCommand($this->root))->run([
                        $taskId, '--resolve', $pending->attention->id, '--by', 'independent-human',
                    ]);
                } finally {
                    ob_end_clean();
                }
                self::assertSame(0, $resolutionExit);
                ++$resolvedBoundaries;
            },
        );
        $done = $watcher->watchAndResume($taskId, 1, 30, $snapshot);
        self::assertTrue($done->complete());
        self::assertSame(2, $host->attentionRequests);
        self::assertSame(2, $resolvedBoundaries);
        self::assertGreaterThan(0, $host->normalExecutions());
        self::assertNull((new ExecutionGateway($this->root))->projection($taskId)->attention);
    }

    public function testApprovedTaskContinuesThroughOneReviewRepairAndRereview(): void
    {
        $taskId = 'TASK-REVIEW-REPAIR';
        ob_start();
        try {
            self::assertSame(0, (new WorkflowPlanCommand($this->root))->run([
                $taskId, '--by', 'owner', '--file', 'src/Foo.php',
                '--goal', 'Repair one in-scope independent review finding and re-review it.',
                '--validation', 'php -l src/Foo.php',
                '--base-commit', $this->base,
            ]));
            self::assertSame(0, (new WorkflowApproveCommand($this->root))->run([
                $taskId,
                '--revision', (string) (new TaskContractStore($this->root))->load($taskId)->revision,
                '--by', 'owner',
            ]));
            self::assertSame(0, (new WorkflowExecutionProfileCommand($this->root))->run([
                $taskId, '--profile', 'surgical', '--by', 'owner',
            ]));
        } finally {
            ob_end_clean();
        }

        ob_start();
        try {
            $exit = (new HostFrontDoorCommand(
                $this->root,
                static function (CompileRequest $request) use ($taskId): CompileResult {
                    mkdir($request->outputDirectory, 0o775, true);
                    file_put_contents($request->outputDirectory . '/meta.json', json_encode([
                        'schema_version' => '1.0',
                        'task_id' => $taskId,
                        'compilation_id' => 'review-repair-fixture',
                        'selected_guidance' => [],
                        'selected_constraints' => [],
                        'output_hashes' => [],
                    ], JSON_THROW_ON_ERROR));
                    file_put_contents($request->outputDirectory . '/system.md', "# Recall\nRepair only approved scope.\n");

                    return new CompileResult($request->outputDirectory, 'review-repair-fixture', str_repeat('a', 64));
                },
            ))->run('enter', [$taskId, '--format=json']);
        } finally {
            ob_end_clean();
        }
        self::assertSame(0, $exit);

        $host = new ReviewRepairHost();
        $projection = $this->coordinator($host)->run($taskId);

        self::assertTrue($projection->complete());
        self::assertSame(2, $host->builderExecutions, 'One approved repair should return to the builder without a separate Attention resolution.');
        self::assertSame(2, $host->reviewerExecutions, 'The repaired candidate must receive a fresh independent review.');
        self::assertNull((new ExecutionGateway($this->root))->projection($taskId)->attention);
    }

    public function testRealCodexAdapterProducesFreshProcessContextEvidenceWithoutCredentials(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('The local Codex fixture uses a POSIX shell executable.');
        }

        $taskId = 'TASK-CODEX-CONTEXT';
        ob_start();
        self::assertSame(0, (new WorkflowPlanCommand($this->root))->run([
            $taskId,
            '--by', 'owner',
            '--file', 'src/Foo.php',
            '--goal', 'Prove fresh context through the real Codex process adapter.',
            '--validation', 'php -l src/Foo.php',
            '--base-commit', $this->base,
        ]));
        self::assertSame(0, (new WorkflowApproveCommand($this->root))->run([
            $taskId,
            '--revision', (string) (new TaskContractStore($this->root))->load($taskId)->revision,
            '--by', 'owner',
        ]));
        self::assertSame(0, (new WorkflowExecutionProfileCommand($this->root))->run([
            $taskId,
            '--profile', 'surgical',
            '--by', 'owner',
        ]));
        ob_end_clean();

        ob_start();
        $exit = (new HostFrontDoorCommand(
            $this->root,
            function (CompileRequest $request) use ($taskId): CompileResult {
                $directory = $request->outputDirectory;
                mkdir($directory, 0o775, true);
                file_put_contents($directory . '/meta.json', json_encode([
                    'schema_version' => '1.0',
                    'task_id' => $taskId,
                    'compilation_id' => 'real-codex-process-fixture',
                    'selected_guidance' => [],
                    'selected_constraints' => [],
                    'output_hashes' => [],
                ], JSON_THROW_ON_ERROR));
                file_put_contents($directory . '/system.md', "# Recall\nStay governed.\n");

                return new CompileResult($directory, 'real-codex-process-fixture', str_repeat('a', 64));
            },
        ))->run('enter', [$taskId, '--format=json']);
        ob_end_clean();
        self::assertSame(0, $exit);

        $fakeCodex = $this->fakeCodexBinary();
        $config = new RunnerConfig(
            ['codex' => ['binary' => $fakeCodex]],
            [
                'investigator' => 'codex',
                'builder' => 'codex',
                'reviewer' => 'codex',
            ],
            60,
            ['PATH'],
        );
        $host = new CodexHostAdapter($fakeCodex);

        $projection = $this->coordinatorWithHost($host, $config)->run($taskId);
        self::assertTrue($projection->complete());

        $state = (new ExecutionStateStore($this->root))->find($taskId);
        self::assertNotNull($state);
        $contexts = [];
        foreach ($state->history as $accepted) {
            if ($accepted->result->contextId !== null) {
                $contexts[$accepted->result->stageId] = $accepted->result->contextId;
            }
        }

        self::assertArrayHasKey('build', $contexts);
        self::assertArrayHasKey('review', $contexts);
        self::assertStringStartsWith('runner-context:sha256:', $contexts['build']);
        self::assertStringStartsWith('runner-context:sha256:', $contexts['review']);
        self::assertNotSame($contexts['build'], $contexts['review']);

        $runtime = (new RuntimeJournal(new RunnerLayout($this->root)))->load($taskId);
        self::assertNotNull($runtime);
        self::assertSame('review', $runtime->stageId);
        self::assertIsInt($runtime->process['pid'] ?? null);
        self::assertIsString($runtime->process['started_at'] ?? null);
        if (PHP_OS_FAMILY === 'Linux') {
            self::assertIsString($runtime->process['process_fingerprint'] ?? null);
        }

        self::assertSame($this->originalSource, file_get_contents($this->root . '/src/Foo.php'));
        self::assertSame('', $this->git(['diff', '--cached', '--name-only']));
        self::assertSame('', $this->git(['status', '--porcelain', '--untracked-files=no']));
    }

    public function testL2ExecutionContractReachesHostInsteadOfConstructionBriefing(): void
    {
        file_put_contents($this->root . '/operating-prompts.json', json_encode([
            'schema_version' => '1.0',
            'prompts' => [[
                'id' => 'test-l2',
                'level' => 2,
                'template' => 'Create a project-specific L1 execution contract.',
            ]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        ob_start();
        self::assertSame(0, (new WorkflowPlanCommand($this->root))->run([
            'TASK-L2',
            '--by', 'owner',
            '--file', 'src/Foo.php',
            '--goal', 'Prove the runner receives the final governed L1.',
            '--validation', 'php -l src/Foo.php',
            '--base-commit', $this->base,
            '--operating-prompt-manifest', 'operating-prompts.json',
            '--operating-prompt', '{"id":"test-l2","arguments":{}}',
        ]));
        self::assertSame(0, (new WorkflowApproveCommand($this->root))->run([
            'TASK-L2',
            '--revision', (string) (new TaskContractStore($this->root))->load('TASK-L2')->revision,
            '--by', 'owner',
        ]));
        self::assertSame(0, (new WorkflowExecutionProfileCommand($this->root))->run([
            'TASK-L2',
            '--profile', 'surgical',
            '--by', 'owner',
        ]));
        ob_end_clean();

        ob_start();
        $exit = (new HostFrontDoorCommand(
            $this->root,
            function (CompileRequest $request): CompileResult {
                $directory = $request->outputDirectory;
                mkdir($directory, 0o775, true);
                file_put_contents($directory . '/meta.json', json_encode([
                    'schema_version' => '1.0',
                    'task_id' => 'TASK-L2',
                    'compilation_id' => 'fixture-l2',
                    'selected_guidance' => [],
                    'selected_constraints' => [],
                    'output_hashes' => [],
                ], JSON_THROW_ON_ERROR));
                file_put_contents(
                    $directory . '/system.md',
                    "# Recall\n## L2 Operational Prompt Construction\nCreate a project-specific L1 execution contract.\n",
                );
                file_put_contents($directory . '/facts.json', json_encode([
                    'schema_version' => '1.0',
                    'bundle_sha256' => str_repeat('a', 64),
                    'facts' => [[
                        'id' => 'operating-prompt.test-l2',
                        'type' => 'operating_prompt',
                        'authority' => 'approved_contract',
                        'source_ref' => 'operating-prompts.json#test-l2',
                        'scope' => ['src/Foo.php'],
                        'payload' => [
                            'prompt_id' => 'test-l2',
                            'level' => 2,
                            'arguments' => [],
                            'content' => 'Create a project-specific L1 execution contract.',
                            'template_sha256' => str_repeat('c', 64),
                        ],
                    ]],
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

                return new CompileResult($directory, 'fixture-l2', str_repeat('a', 64));
            },
        ))->run('enter', ['TASK-L2', '--format=json']);
        ob_end_clean();
        self::assertSame(1, $exit, 'L2 enter must remain blocked until the concrete L1 exists.');

        (new ExecutionContractStore($this->root))->writeReady('TASK-L2', 'constructor', <<<'MD'
## Goal
Execute the approved runner integration proof.

## Context
The acting host must consume this exact final L1, not the construction briefing.

## Constraints
Stay inside the approved task scope and preserve Loop authority.

## Verification
Run the existing Runner integration and static-analysis suites.

## Done When
Every acting host prompt contains this final contract and no L2 construction instruction.
MD);

        $host = new OutcomeHost();
        $projection = $this->coordinator($host)->run('TASK-L2');

        self::assertTrue($projection->complete());
        self::assertSame(3, $host->executions);
        self::assertCount(3, $host->prompts);
        foreach ($host->prompts as $prompt) {
            self::assertStringContainsString('# Governed execution contract', $prompt);
            self::assertStringContainsString('The acting host must consume this exact final L1', $prompt);
            self::assertStringNotContainsString('# Governed Recall', $prompt);
            self::assertStringNotContainsString('L2 Operational Prompt Construction', $prompt);
            self::assertStringNotContainsString('Create a project-specific L1 execution contract.', $prompt);
        }
    }

    private function coordinatorWithHost(HostAdapter $host, RunnerConfig $config): ExecutionCoordinator
    {
        $layout = new RunnerLayout($this->root);
        $supervisor = new ForegroundProcessSupervisor();
        $git = new GitCommand($supervisor, ['PATH' => (string) getenv('PATH')]);

        return new ExecutionCoordinator(
            new AgentLoopExecutionGateway(new ExecutionGateway($this->root)),
            new RuntimeJournal($layout),
            new RunWorkspaceManager($layout, new GitWorktreeService($git), new WorkspaceCandidateHasher($git)),
            new CompletionEnvelopeParser(),
            $config,
            ['codex' => $host],
            $supervisor,
            new DiagnosticLogStore($layout),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function ambiguousCompletions(): iterable
    {
        $rest = '"summary":"HOST_UNAVAILABLE: quoted","artifact_references":[],"validation_references":[]';
        yield 'top-level name, escaped' => ['{"outcome":"blocked",' . $rest . ',"\u006futcome":"completed"}', 'duplicate top-level completion object member.'];
        yield 'name in the second finding, escaped' => [
            '{"outcome":"completed",' . $rest . ',"findings":[{"id":"F1","severity":"INFO","message":"m","evidence":[]},'
                . '{"id":"F2","severity":"FAIL","message":"m","evidence":[],"\u0073everity":"INFO"}]}',
            'duplicate nested completion object member.',
        ];
    }

    #[DataProvider('ambiguousCompletions')]
    public function testARepeatedNameInTheHostsResultEndsWithTheInvalidResultExitCodeAndIsNotSubmitted(string $json, string $reason): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('The local Codex fixture uses a POSIX shell executable.');
        }

        $this->enterApprovedTask('surgical');
        file_put_contents($this->root . '/completion', 'AGENT_LOOP_STAGE_RESULT ' . $json . "\n");
        $codex = $this->root . '/codex';
        file_put_contents($codex, "#!/bin/sh\nif [ \"$1\" = --version ]; then echo 'codex-fake 1.0.0'; exit 0; fi\ncat > /dev/null\ncat " . escapeshellarg($this->root . '/completion') . "\n");
        self::assertTrue(chmod($codex, 0o755));
        $config = (new RunnerLayout($this->root))->config();
        if (!is_dir(dirname($config))) {
            self::assertTrue(mkdir(dirname($config), 0o775, true));
        }
        file_put_contents($config, json_encode([
            'schema_version' => 1,
            'hosts' => ['codex' => ['binary' => $codex]],
            'roles' => ['investigator' => 'codex', 'builder' => 'codex', 'reviewer' => 'codex'],
        ], JSON_THROW_ON_ERROR));

        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/bin/agent-loop-runner', 'run', 'TASK-1'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(ExitCode::INVALID_STAGE_RESULT, proc_close($process), $stdout . $stderr);
        self::assertStringContainsString('INVALID_STAGE_RESULT: ' . $reason, $stderr);
        $state = (new ExecutionStateStore($this->root))->find('TASK-1');
        self::assertNotNull($state);
        self::assertSame([], $state->history);
    }

    /** @return non-empty-string */
    private function fakeCodexBinary(): string
    {
        $directory = $this->root . '/fake-bin';
        if (!is_dir($directory)) {
            self::assertTrue(mkdir($directory, 0o775, true));
        }

        $path = $directory . '/codex';
        $script = <<<'BASH'
#!/usr/bin/env bash
set -euo pipefail

if [[ "${1:-}" == "--version" ]]; then
    printf '%s\n' 'codex-fake 1.0.0'
    exit 0
fi

if [[ "${1:-}" != "exec" || "${2:-}" != "--ephemeral" || "${3:-}" != "-" || "$#" -ne 3 ]]; then
    printf '%s\n' 'unexpected codex invocation' >&2
    exit 64
fi

prompt="$(cat)"

if grep -Fq 'Role: investigator' <<<"$prompt"; then
    printf '%s\n' 'AGENT_LOOP_STAGE_RESULT {"outcome":"completed","summary":"investigated","artifact_references":[],"validation_references":[]}'
    exit 0
fi

if grep -Fq 'Role: builder' <<<"$prompt"; then
    printf '%s\n' '<?php final class Foo { public const string BUILT = "real-process"; }' > src/Foo.php
    printf '%s\n' 'AGENT_LOOP_STAGE_RESULT {"outcome":"completed","summary":"built","artifact_references":["src/Foo.php"],"validation_references":[]}'
    exit 0
fi

if grep -Fq 'Role: reviewer' <<<"$prompt"; then
    printf '%s\n' 'AGENT_LOOP_STAGE_RESULT {"outcome":"pass","summary":"reviewed","artifact_references":["src/Foo.php"],"validation_references":[]}'
    exit 0
fi

printf '%s\n' 'unknown role in prompt' >&2
exit 65
BASH;

        self::assertNotFalse(file_put_contents($path, $script));
        self::assertTrue(chmod($path, 0o755));

        return $path;
    }

    /** finish's next action names the exact blind-spot report digest that the acknowledgement must bind to. */
    private function reviewedReportSha256(): string
    {
        $next = $this->finish(['TASK-1', '--format=json'])['next_action'] ?? null;
        self::assertIsString($next);
        if (preg_match('/--reviewed-report-sha256 (sha256:[0-9a-f]{64})/', $next, $match) !== 1) {
            self::fail('finish did not ask for the review acknowledgement: ' . $next);
        }

        return $match[1];
    }

    /** Runner leaves the reviewed candidate in its Run worktree; adopting it into the checkout is the operator's step. */
    private function adoptCandidate(string $runId): void
    {
        $worktree = (new RunnerLayout($this->root))->worktree('TASK-1', $runId);
        self::assertTrue(copy($worktree . '/src/Foo.php', $this->root . '/src/Foo.php'));
    }

    /**
     * @param list<string> $arguments
     * @return array<string, mixed>
     */
    private function finish(array $arguments, bool $expectSuccess = true): array
    {
        ob_start();
        try {
            $exit = (new HostFrontDoorCommand($this->root))->run('finish', $arguments);
        } finally {
            $output = (string) ob_get_clean();
        }
        $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        if ($expectSuccess) {
            self::assertArrayNotHasKey('error', $decoded, $output);
        }
        $result = [];
        foreach ($decoded as $key => $value) {
            $result[(string) $key] = $value;
        }
        $result['exit'] = $exit;

        return $result;
    }

    private function enterApprovedTask(string $profile, bool $realRecall = false): void
    {
        ob_start();
        try {
            self::assertSame(0, (new WorkflowPlanCommand($this->root))->run([
                'TASK-1',
                '--by', 'owner',
                '--file', 'src/Foo.php',
                '--goal', 'Prove runner orchestration.',
                '--validation', 'php -l src/Foo.php',
                '--base-commit', $this->base,
            ]));
            self::assertSame(0, (new WorkflowApproveCommand($this->root))->run([
                'TASK-1',
                '--revision', (string) (new TaskContractStore($this->root))->load('TASK-1')->revision,
                '--by', 'owner',
            ]));
            self::assertSame(0, (new WorkflowExecutionProfileCommand($this->root))->run(['TASK-1', '--profile', $profile, '--by', 'owner']));
            // The fixture compile skips the validation plan, which finish's deterministic blind-spot gate requires.
            self::assertSame(0, ($realRecall ? new HostFrontDoorCommand($this->root) : new HostFrontDoorCommand(
                $this->root,
                static function (CompileRequest $request): CompileResult {
                    mkdir($request->outputDirectory, 0o775, true);
                    file_put_contents($request->outputDirectory . '/meta.json', json_encode([
                        'schema_version' => '1.0',
                        'task_id' => 'TASK-1',
                        'compilation_id' => 'fixture',
                        'selected_guidance' => [],
                        'selected_constraints' => [],
                        'output_hashes' => [],
                    ], JSON_THROW_ON_ERROR));
                    file_put_contents($request->outputDirectory . '/system.md', "# Recall\nStay governed.\n");

                    return new CompileResult($request->outputDirectory, 'fixture', str_repeat('a', 64));
                },
            ))->run('enter', ['TASK-1', '--format=json']));
        } finally {
            ob_end_clean();
        }
    }

    private function coordinator(HostAdapter $host, ?CoordinatorHook $hook = null): ExecutionCoordinator
    {
        $layout = new RunnerLayout($this->root);
        $supervisor = new ForegroundProcessSupervisor();
        $git = new GitCommand($supervisor, ['PATH' => (string) getenv('PATH')]);

        return new ExecutionCoordinator(
            new AgentLoopExecutionGateway(new ExecutionGateway($this->root)),
            new RuntimeJournal($layout),
            new RunWorkspaceManager($layout, new GitWorktreeService($git), new WorkspaceCandidateHasher($git)),
            new CompletionEnvelopeParser(),
            RunnerConfig::defaults(),
            ['codex' => $host, 'claude' => $host],
            $supervisor,
            new DiagnosticLogStore($layout),
            ...($hook === null ? [] : [$hook]),
        );
    }

    /** @param list<string> $arguments */
    private function git(array $arguments): string
    {
        $process = proc_open(
            ['git', '-C', $this->root, ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), (string) $stderr);

        return trim((string) $stdout);
    }
}

final class OutcomeHost implements HostAdapter
{
    public int $executions = 0;
    public int $environmentBoundExecutions = 0;

    /** @var list<string> */
    public array $prompts = [];

    public function id(): string
    {
        return 'fake';
    }

    public function probe(ProcessSupervisor $processSupervisor, string $workingDirectory, array $environment): HostAvailability
    {
        return new HostAvailability('fake', 'fake', '1', null);
    }

    public function execute(HostExecutionRequest $request, ProcessSupervisor $processSupervisor): HostExecutionResult
    {
        ++$this->executions;
        $this->prompts[] = $request->prompt;
        $startedAt = '2026-01-01T00:00:00+00:00';
        $request->observer->started(30_000 + $this->executions, $startedAt);
        if (str_contains($request->prompt, '# Current bounded execution environment')
            && str_contains($request->prompt, 'Observation digest: sha256:')) {
            ++$this->environmentBoundExecutions;
        }
        $artifactReferences = [];
        if ($request->roleId === 'builder') {
            file_put_contents(
                $request->workingDirectory . '/src/Foo.php',
                "<?php\nfinal class Foo { public const string BUILT = 'runner'; }\n",
            );
            $artifactReferences[] = 'src/Foo.php';
        } elseif (!in_array($request->roleId, ['investigator', 'builder', 'hardening'], true)) {
            // Current Loop requires every passing review stage to cite changed candidate files.
            $artifactReferences[] = 'src/Foo.php';
        }
        $outcome = in_array($request->roleId, ['investigator', 'builder', 'hardening'], true)
            ? 'completed'
            : 'pass';
        $stdout = 'AGENT_LOOP_STAGE_RESULT ' . json_encode([
            'outcome' => $outcome,
            'summary' => 'fixture ' . $request->roleId,
            'artifact_references' => $artifactReferences,
            'validation_references' => [],
        ], JSON_THROW_ON_ERROR) . "\n";

        return new HostExecutionResult(
            'fake',
            new ProcessResult(0, $stdout, '', false, $startedAt, '2026-01-01T00:01:00+00:00'),
        );
    }
}

/**
 * Deterministic fake provider: the first two investigator results request
 * real, user-resolvable Loop Attentions; later stages use OutcomeHost.
 */
final class AttentionTwiceHost implements HostAdapter
{
    public int $attentionRequests = 0;
    private readonly OutcomeHost $delegate;

    public function __construct()
    {
        $this->delegate = new OutcomeHost();
    }

    public function id(): string
    {
        return $this->delegate->id();
    }

    public function probe(ProcessSupervisor $processSupervisor, string $workingDirectory, array $environment): HostAvailability
    {
        return $this->delegate->probe($processSupervisor, $workingDirectory, $environment);
    }

    public function normalExecutions(): int
    {
        return $this->delegate->executions;
    }

    public function execute(HostExecutionRequest $request, ProcessSupervisor $processSupervisor): HostExecutionResult
    {
        if ($request->roleId !== 'investigator' || $this->attentionRequests >= 2) {
            return $this->delegate->execute($request, $processSupervisor);
        }

        ++$this->attentionRequests;
        $startedAt = '2026-01-01T00:00:00+00:00';
        $request->observer->started(49_999, $startedAt);

        return new HostExecutionResult(
            'fake',
            new ProcessResult(
                0,
                'AGENT_LOOP_STAGE_RESULT ' . json_encode([
                    'outcome' => 'needs_clarification',
                    'summary' => 'A human must clarify first.',
                    'artifact_references' => [],
                    'validation_references' => [],
                ], JSON_THROW_ON_ERROR) . "\n",
                '',
                false,
                $startedAt,
                '2026-01-01T00:01:00+00:00',
            ),
        );
    }
}

/** One reviewer finding is repaired and independently reviewed again within the approved Run. */
final class ReviewRepairHost implements HostAdapter
{
    public int $builderExecutions = 0;
    public int $reviewerExecutions = 0;

    public function id(): string
    {
        return 'review-repair-fixture';
    }

    public function probe(ProcessSupervisor $processSupervisor, string $workingDirectory, array $environment): HostAvailability
    {
        return new HostAvailability($this->id(), $this->id(), '1', null);
    }

    public function execute(HostExecutionRequest $request, ProcessSupervisor $processSupervisor): HostExecutionResult
    {
        $references = [];
        $outcome = 'completed';
        if ($request->roleId === 'builder') {
            ++$this->builderExecutions;
            file_put_contents(
                $request->workingDirectory . '/src/Foo.php',
                $this->builderExecutions === 1
                    ? "<?php\nfinal class Foo { public const string BUILT = 'initial'; }\n"
                    : "<?php\nfinal class Foo { public const string BUILT = 'repaired'; }\n",
            );
            $references[] = 'src/Foo.php';
        } elseif ($request->roleId === 'reviewer') {
            ++$this->reviewerExecutions;
            $references[] = 'src/Foo.php';
            $outcome = $this->reviewerExecutions === 1 ? 'changes_required' : 'pass';
        }

        $startedAt = '2026-01-01T00:00:00+00:00';
        $request->observer->started(80_000 + $this->builderExecutions + $this->reviewerExecutions, $startedAt);

        return new HostExecutionResult(
            $this->id(),
            new ProcessResult(0, 'AGENT_LOOP_STAGE_RESULT ' . json_encode([
                'outcome' => $outcome,
                'summary' => $this->reviewerExecutions === 1 ? 'Fix the identified in-scope finding.' : 'Review complete.',
                'artifact_references' => $references,
                'validation_references' => [],
            ], JSON_THROW_ON_ERROR) . "\n", '', false, $startedAt, '2026-01-01T00:01:00+00:00'),
        );
    }
}

/** Like OutcomeHost, and adds the configured observations to the completion marker of the named roles. */
final class ObservationHost implements HostAdapter
{
    private int $executions = 0;

    /** @var array<string, string> the last prompt each role received */
    public array $prompts = [];

    /** @param array<string, list<non-empty-string>> $observationsByRole */
    public function __construct(private readonly array $observationsByRole)
    {
    }

    public function id(): string
    {
        return 'fake';
    }

    public function probe(ProcessSupervisor $processSupervisor, string $workingDirectory, array $environment): HostAvailability
    {
        return new HostAvailability('fake', 'fake', '1', null);
    }

    public function execute(HostExecutionRequest $request, ProcessSupervisor $processSupervisor): HostExecutionResult
    {
        ++$this->executions;
        $this->prompts[(string) $request->roleId] = $request->prompt;
        $startedAt = '2026-01-01T00:00:00+00:00';
        $request->observer->started(60_000 + $this->executions, $startedAt);
        $mutating = in_array($request->roleId, ['investigator', 'builder', 'hardening'], true);
        if ($request->roleId === 'builder') {
            file_put_contents($request->workingDirectory . '/src/Foo.php', "<?php\nfinal class Foo { public const string BUILT = 'runner'; }\n");
        }
        $payload = [
            'outcome' => $mutating ? 'completed' : 'pass',
            'summary' => 'fixture ' . $request->roleId,
            'artifact_references' => $request->roleId === 'investigator' ? [] : ['src/Foo.php'],
            'validation_references' => [],
        ];
        $observations = $this->observationsByRole[(string) $request->roleId] ?? [];
        if ($observations !== []) {
            $payload['observations'] = $observations;
        }

        return new HostExecutionResult(
            'fake',
            new ProcessResult(0, 'AGENT_LOOP_STAGE_RESULT ' . json_encode($payload, JSON_THROW_ON_ERROR) . "\n", '', false, $startedAt, '2026-01-01T00:01:00+00:00'),
        );
    }
}

final class ThrowAtBoundaryHook implements CoordinatorHook
{
    private int $seen = 0;

    /** @param positive-int $occurrence crash on this occurrence of the boundary */
    public function __construct(private readonly string $boundary, private readonly int $occurrence = 1)
    {
    }

    public function reached(string $boundary): void
    {
        if ($boundary === $this->boundary && ++$this->seen === $this->occurrence) {
            throw new InjectedBoundaryCrash();
        }
    }
}

final class InjectedBoundaryCrash extends \RuntimeException
{
}

/** Delegates to the real gateway, but its submission fails like an agent-loop I/O error would. */
final class OperationalSubmitFailureGateway implements \voku\AgentLoopRunner\Execution\ExecutionGatewayPort
{
    public int $submissions = 0;

    public function __construct(private readonly \voku\AgentLoopRunner\Execution\ExecutionGatewayPort $inner)
    {
    }

    public function projection(string $taskId): \voku\AgentLoop\Execution\ExecutionProjection
    {
        return $this->inner->projection($taskId);
    }

    public function prepareStage(string $taskId, string $stageId): \voku\AgentLoop\Execution\StageExecutionBundle
    {
        return $this->inner->prepareStage($taskId, $stageId);
    }

    public function prepareStageForEnvironment(string $taskId, string $stageId, \voku\AgentLoop\Execution\ExecutionEnvironmentObservation $observation): \voku\AgentLoop\Execution\StageExecutionBundle
    {
        return $this->inner->prepareStageForEnvironment($taskId, $stageId, $observation);
    }

    public function recordStageCandidate(\voku\AgentLoop\Execution\StageCandidateObservation $observation): string
    {
        return $this->inner->recordStageCandidate($observation);
    }

    public function recordStageArtifact(\voku\AgentLoop\Execution\StageArtifactObservation $observation): string
    {
        return $this->inner->recordStageArtifact($observation);
    }

    public function submitStageResult(\voku\AgentLoop\Execution\StageResult $result): \voku\AgentLoop\Execution\ExecutionProjection
    {
        ++$this->submissions;

        throw new \RuntimeException('Unable to write execution state.');
    }

    public function runDeterministicStage(string $taskId, string $stageId, ?string $candidateWorkspace = null): \voku\AgentLoop\Execution\ExecutionProjection
    {
        return $this->inner->runDeterministicStage($taskId, $stageId, $candidateWorkspace);
    }
}
