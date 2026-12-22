<?php
declare(strict_types=1);
namespace voku\AgentLoopRunner\Tests\Unit\Application;
use FilesystemIterator;
use PhpToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;
use voku\AgentLoopRunner\Application\ExitCode;
use voku\AgentLoopRunner\Application\RunnerApplication;
final class RunnerApplicationTest extends TestCase
{
    /** Every code word that Runner puts at the start of a message, with its exit code. */
    private const array EXIT_CODES = [
        'HOST_UNAVAILABLE' => ExitCode::HOST_UNAVAILABLE,
        'QUOTA_LIMIT_REACHED' => ExitCode::HOST_UNAVAILABLE,
        'PROCESS_FAILED' => ExitCode::PROCESS_FAILED,
        'PROCESS_TIMEOUT' => ExitCode::PROCESS_TIMEOUT,
        'INVALID_STAGE_RESULT' => ExitCode::INVALID_STAGE_RESULT,
        'STALE_RUN' => ExitCode::STALE_STATE,
        'STALE_WORKSPACE' => ExitCode::STALE_STATE,
        'STALE_ENVIRONMENT_OBSERVATION' => ExitCode::STALE_STATE,
        'TRANSITION_REJECTED' => ExitCode::TRANSITION_REJECTED,
        'WAITING_FOR_ATTENTION' => ExitCode::WAITING_FOR_ATTENTION,
        'WATCH_LIMIT' => ExitCode::WAITING_FOR_ATTENTION,
        'WATCH_TIMEOUT' => ExitCode::WATCH_TIMEOUT,
        'PROCESS_CANCELLED' => ExitCode::PROCESS_CANCELLED,
        // Has no exit code of its own.
        'PERMISSION_UNREPRESENTABLE' => ExitCode::INTERNAL,
    ];

    public function testUsageIsMachineDistinguishable():void{self::assertSame(ExitCode::USAGE,(new RunnerApplication(__DIR__))->run([]));}
    public function testMissingTaskIsUsage():void{self::assertSame(ExitCode::USAGE,(new RunnerApplication(__DIR__))->run(['status']));}
    public function testWatchNeedsTask(): void
    {
        self::assertSame(ExitCode::USAGE, (new RunnerApplication(__DIR__))->run(['watch']));
    }

    public function testWatchRejectsInvalidPollingLimitsBeforeTouchingOwner(): void
    {
        self::assertSame(
            ExitCode::USAGE,
            (new RunnerApplication(__DIR__))->run(['watch', 'TASK-1', '--interval-seconds=0']),
        );
    }

    public function testRunRejectsUnknownOptionsInsteadOfIgnoringThem(): void
    {
        self::assertSame(
            ExitCode::USAGE,
            (new RunnerApplication(__DIR__))->run(['run', 'TASK-1', '--not-an-option']),
        );
    }

    public function testRunWatchRejectsInvalidPollingBeforeStartingHost(): void
    {
        self::assertSame(
            ExitCode::USAGE,
            (new RunnerApplication(__DIR__))->run(['run', 'TASK-1', '--watch', '--timeout-seconds=0']),
        );
    }

    public function testResumeRejectsDuplicateWatchSwitch(): void
    {
        self::assertSame(
            ExitCode::USAGE,
            (new RunnerApplication(__DIR__))->run(['resume', 'TASK-1', '--watch', '--watch']),
        );
    }

    public function testATaskIdThatLooksLikeACodeWordDoesNotSelectTheExitCode(): void
    {
        self::assertSame(ExitCode::INTERNAL, (new RunnerApplication(__DIR__))->run(['status', 'STALE_1']));
    }

    /** @return iterable<string, array{string}> */
    public static function codedMessagesInSource(): iterable
    {
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
            foreach (PhpToken::tokenize((string) file_get_contents($file->getPathname())) as $token) {
                if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]) && preg_match('/[A-Z]+(?:_[A-Z]+)+: /', $token->text) === 1) {
                    yield $file->getFilename() . ':' . $token->line => [trim($token->text, '\'"')];
                }
            }
        }
    }

    #[DataProvider('codedMessagesInSource')]
    public function testEveryCodedMessageOfRunnerStartsWithACodeWordThatHasItsExitCode(string $message): void
    {
        self::assertMatchesRegularExpression('/\A[A-Z]+(?:_[A-Z]+)+: /', $message);
        $word = (string) strstr($message, ':', true);
        self::assertArrayHasKey($word, self::EXIT_CODES);
        self::assertSame(self::EXIT_CODES[$word], $this->failureCode(new RuntimeException($message . ' /srv/HOST_UNAVAILABLE: STALE_RUN: x')));
    }

    /** @return iterable<string, array{Throwable, int}> */
    public static function agentLoopFailures(): iterable
    {
        yield 'stale candidate' => [new RuntimeException('STALE_CANDIDATE: git merge-base failed in the verify workspace: fatal: no HOST_UNAVAILABLE'), ExitCode::STALE_STATE];
        yield 'stale evidence' => [new RuntimeException('STALE_EVIDENCE: owner evidence does not match the current execution binding.'), ExitCode::STALE_STATE];
        yield 'stale stage result' => [new RuntimeException('STALE_STAGE_RESULT: accepted stage result predates the latest candidate recovery and cannot be replayed.'), ExitCode::STALE_STATE];
        yield 'invalid citation' => [new RuntimeException('INVALID_STAGE_RESULT: artifact citation contains an unsafe path segment.'), ExitCode::INVALID_STAGE_RESULT];
        yield 'word without an exit code' => [new RuntimeException('CANDIDATE_MISMATCH: a declared validation command changed the governed candidate.'), ExitCode::INTERNAL];
        // ExecutionGateway puts its own sentence before the error that it wraps.
        $wrapped = new RuntimeException('STALE_CANDIDATE: git add failed in the verify workspace: fatal');
        yield 'wrapped stale candidate' => [new RuntimeException('CANDIDATE_MISMATCH: a declared validation command changed the governed candidate while it was being verified. ' . $wrapped->getMessage(), 0, $wrapped), ExitCode::STALE_STATE];
    }

    #[DataProvider('agentLoopFailures')]
    public function testFailuresOfAgentLoopKeepTheirExitCode(Throwable $failure, int $exitCode): void
    {
        self::assertSame($exitCode, $this->failureCode($failure));
    }

    /** @return iterable<string, array{string, int}> */
    public static function codeWordsInsideAMessage(): iterable
    {
        yield 'artifact reference' => ['INVALID_STAGE_RESULT: requested artifact does not exist: docs/HOST_UNAVAILABLE.md', ExitCode::INVALID_STAGE_RESULT];
        yield 'task id' => ['STALE_RUN: runtime identity conflicts with authoritative projection. Run "agent-loop-runner cleanup PROCESS_FAILED" to retire the reconciled workspace and record.', ExitCode::STALE_STATE];
        yield 'path' => ['Unable to read execution plan: /srv/STALE_BRANCH/plan.json', ExitCode::INTERNAL];
        yield 'quoted Git error' => ["MISSING_EVIDENCE: cited file is not present in the governed Git object: fatal: path 'docs/PROCESS_TIMEOUT: notes.md' does not exist", ExitCode::INTERNAL];
        yield 'later line' => ["Candidate validation command failed\nSTALE_RUN: printed by the command", ExitCode::INTERNAL];
        yield 'message that starts with a file name' => ['STALE_notes.json is not valid JSON: Syntax error', ExitCode::INTERNAL];
    }

    #[DataProvider('codeWordsInsideAMessage')]
    public function testACodeWordInsideAMessageDoesNotSelectTheExitCode(string $message, int $exitCode): void
    {
        self::assertSame($exitCode, $this->failureCode(new RuntimeException($message)));
    }

    private function failureCode(Throwable $failure): mixed
    {
        $application = new RunnerApplication(__DIR__);

        return (new \ReflectionMethod($application, 'failureCode'))->invoke($application, $failure);
    }
}
