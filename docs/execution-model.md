# Execution and restart model

Runner observations progress through `prepared`, `process_started`, `process_exited`, `result_persisted`, `submission_attempted`, `reconciled_accepted`, `waiting_for_attention`, `failed`, and `cancelled`. These labels do not duplicate agent-loop's state machine.

Every `run`/`resume` takes a nonblocking per-task Runner execution lock before reconciliation, then reloads the typed `ExecutionProjection`. Run, Contract revision, plan digest, stage, attempt, base, and candidate mismatches fail closed. Read-only stages must preserve the candidate hash. Attention stops execution. Process exit zero, prose, and file presence never imply acceptance.

Runtime JSON uses a same-directory temporary file, flush/`fsync()` where available, restrictive permissions, and atomic same-filesystem rename. Corrupt or partial JSON is rejected rather than repaired. This provides atomic visibility and process-crash/restart safety for the supported execution model. PHP does not expose a portable parent-directory `fsync`, so the Runner does **not** claim that the rename itself is durable across sudden kernel/power loss on every platform. A total power loss after host execution but before the journal directory entry is durably committed is outside the exactly-once guarantee; after normal process failure/restart, reconciliation always consults fresh `agent-loop` authority before another host invocation.


## Process context lineage

When an agent-loop stage bundle declares `context_id_required`, Runner derives a
bounded opaque context id from the observed process PID, `started_at`, and the
optional `/proc` process fingerprint. Stage, role, host label, attempt, and
submission identity are deliberately excluded: those workflow values differ by
construction and therefore cannot prove process separation. The id is
deterministic for one already-executed process, so restoring a persisted
`StageResult` after a normal Runner restart keeps exactly the same context
lineage. A genuinely new observed process gets a different identity; if the
same observed process were reused by another stage, it would get the same id and
Loop's `fresh_required` authority would reject it.

This is deliberately a **process-level** claim. It proves that Runner did not
satisfy an independent-review stage by continuing the predecessor stage inside
the same supervised process attempt. It does not claim that a provider has no
hidden account-global, server-side, cache, or model state.

## Validation commands run inside the worktree

Every governed Run executes in an isolated Git worktree created from the Contract base commit, so it contains tracked files only. Untracked, ignored, and generated directories of the user's checkout, notably `vendor/`, are not present, and Runner does not symlink, copy, or install them.

Invariant: a Contract's validation commands must be executable inside that worktree without undeclared dependencies. A command that needs `vendor/bin/...` can only pass if the dependency is tracked or the Contract itself declares the step that provides it. List every mandatory gate, including PHPStan, in the Contract; Runner does not infer gates from CI configuration.

Declare the preparation as the first validation command, so it is explicit, recorded and executed in the same worktree:

```bash
agent-loop workflow plan TASK ... \
  --validation "composer install --no-interaction --no-progress" \
  --validation "vendor/bin/phpunit tests/Unit/SomeTest.php" \
  --validation "vendor/bin/phpstan analyse --configuration=phpstan.neon.dist --memory-limit=512M --no-progress"
```

The builder may run these exact commands (they are its only Bash permissions), and the deterministic `verify` stage runs them again, in order, in the Run worktree that holds the candidate. A gitignored `vendor/` created there does not change the candidate identity, and the user's checkout is never prepared. Without the declared step, `vendor/bin/...` fails in the worktree (exit 127) and the Run stops at Attention instead of completing. The preparation needs whatever the command itself needs, for example network or a Composer cache.

`agent-loop-runner doctor TASK` gives an advisory, read-only check of the current stage's declared validation commands, read through `ExecutionGateway` against the Contract base commit. Each command is reported as `ok`, `missing_worktree_dependency` (with the relative `vendor/` path that is not tracked in the base commit), or `not_inspectable` (with a reason; commands that are not plain space-separated tokens are never parsed). The `validation` object always carries a note that coverage of mandatory CI gates is not checked. These are warnings only: they do not change exit codes, stage execution, or validation acceptance. Each command is inspected on its own against the base commit, so a `vendor/` path is still reported as `missing_worktree_dependency` when an earlier declared command, such as `composer install`, provides it.

`agent-loop-runner doctor` (with or without `TASK`) also reports `dependencies`: whether the packages installed in the project root's Composer vendor directory match `composer.lock` (#144). It compares each locked package's version and source reference with `vendor/composer/installed.json`, or the `config.vendor-dir` that `composer.json` names. A `--no-dev` install is compared with the production packages only. The status is `ok`, `drift` (counts of `missing`, `changed` and `unexpected` packages, with at most 20 names per list, and `repair: composer install`), `not_installed` (lock present, nothing installed), `no_lock`, or `not_inspectable` (with a reason, for example invalid JSON, a lock without a `packages` list, installed metadata that does not record whether dev packages were installed, or a `vendor-dir` that is not a plain relative path). Like the validation check, it is a warning only: it installs nothing and never changes the exit code. It checks the project root, not a Run worktree, and covers Composer only.

## Adopting a completed candidate

When `agent-loop-runner status TASK` reports `authority.complete: true`, the governed candidate exists only as uncommitted changes in the Run worktree below `.agent-loop-runner/worktrees/` (`git worktree list` shows the path). Runner never commits, pushes, or copies it into your checkout, and `cleanup` refuses a worktree with changes (`Refusing to remove dirty Run workspace`, exit code `70`). Adopt the candidate first, from a clean checkout of the Contract base commit:

```bash
WT=.agent-loop-runner/worktrees/<run-directory>
BASE=<contract base commit>

# 1. Copy the candidate, including new and deleted files, into your checkout.
git -C "$WT" add -A
git -C "$WT" diff --cached --binary "$BASE" | git apply --index

# 2. Close the governed task in your checkout. finish runs the Contract's
#    validation commands here, then routes review and Learning.
vendor/bin/agent-loop finish TASK --format=json

# 3. Discard the worktree copy and remove the Run workspace.
git -C "$WT" reset -q --hard
vendor/bin/agent-loop-runner cleanup TASK
```

Ignored files are not part of the candidate. Neither `git add -A` nor the candidate identity includes them, and `reset --hard` leaves an ignored `vendor/` in place; `cleanup` then removes the worktree. To prove that your checkout holds exactly the governed candidate, compare `git write-tree` after step 1 with the tree part of `authority.candidate_revision` (`git-tree-v1:<base>:<tree>`). Because `finish` validates your checkout, its first declared validation command (for example `composer install`) prepares your checkout as well.

## Attention and recovery

**`WAITING_FOR_ATTENTION`.** When the freshly loaded `ExecutionProjection` carries an Attention, `run` and `resume` stop before any host invocation. They write `WAITING_FOR_ATTENTION: <attention-id>` to stderr and exit with code `16` (`ExitCode::WAITING_FOR_ATTENTION`). When an Attention is already open, Runner starts no process. The check runs once per reconciliation iteration, before any host invocation. An Attention does not interrupt a provider process that is already running: if an Attention is raised during an active invocation, that invocation finishes, Runner then attempts to submit its result, and Loop rejects a new submission while an Attention is open (`Execution is waiting for Attention <id>`). The next `run`/`resume` stops at the check above.

**`PROCESS_CANCELLED`.** `agent-loop-runner cancel TASK` signals the active provider process and records the attempt as cancelled. The in-flight `run` or `resume` exits with code `17` (`ExitCode::PROCESS_CANCELLED`), even if the provider returns success after the cancellation was recorded. Runner does not submit that output to Loop. The cancellation remains terminal in the journal; after the command exits, inspect the Run worktree for edits before `cleanup` (which still refuses a dirty worktree).

**Where the id is visible.** The Attention id is in the stderr message above and in `agent-loop-runner status TASK` as `authority.attention_id` (`null` when there is no Attention). Both come from the Loop projection.

**Who resolves it.** Attention is owned and resolved by `agent-loop` (`workflow attention --resolve`). Runner never resolves, clears, or works around an Attention; its journal label `waiting_for_attention` is only an observation. After Loop resolves the Attention, run `resume TASK` (or `run TASK`).

**What `run`/`resume` do after an interruption.** Both take the per-task execution lock and enter the same reconciliation. It handles an Attention stop and a Runner restart after the provider process has exited:

1. Reload the Loop projection. It wins over any old Runner-private journal state.
2. Fail closed with `STALE_RUN` if the journal's Run, Contract revision, or plan digest differs from the projection. The message names `agent-loop-runner cleanup TASK` as the way forward.
3. If the journal belongs to a stage or attempt Loop has already moved past, mark it `reconciled_accepted`; that stage is not re-run.
4. If a stage result was persisted but not yet accepted, resubmit that result to Loop instead of invoking the host again; Loop decides whether to accept it.
5. If the process exited before a result was submitted and its completion envelope was recorded, resume from that envelope in the owned workspace. The stage is prepared and run only when there is no prior attempt or the prior attempt is still `prepared`; any other incomplete observation fails closed (see below).

Process exit status never implies acceptance; only Loop accepts a stage result.

**Runner killed while the provider process was running.** If the Runner process itself is killed (for example `kill -9`) after it recorded `process_started` and before it recorded the process exit, the journal keeps `process_started` with no exit evidence, and the provider process is not stopped with the Runner. `run` and `resume` then fail closed with `PROCESS_FAILED: incomplete prior process observation requires operator evidence`, and `cancel` fails with `owned process identity is stale` once the process is gone. No stage is re-run and Loop's projection is unchanged. The operator exit is `abandon` followed by `cleanup`; see [Abandoning a stale attempt](#abandoning-a-stale-attempt).

**Provider process ended without a usable result.** If the process timed out, failed, or ended with a completion marker that Runner refuses (missing, malformed or outside the protocol), Runner records `process_exited` with the exit evidence and without a completion envelope. The command exits with 12, 11 or 13, and Loop's projection is unchanged. `run` and `resume` then fail closed with `PROCESS_FAILED: prior process exit has no durable parsed completion envelope`. Inspect the Run worktree, discard its changes, run `cleanup` (it refuses a dirty worktree), then `run` starts the stage again. `abandon` is not needed, because the exit is recorded.

**Which exit code a failure gets.** A command that fails writes the error message to stderr. The code word at its start selects the exit code: `HOST_UNAVAILABLE` and `QUOTA_LIMIT_REACHED` 10, `PROCESS_FAILED` 11, `PROCESS_TIMEOUT` 12, `INVALID_STAGE_RESULT` 13, every `STALE_...` word 14, `TRANSITION_REJECTED` 15, `WAITING_FOR_ATTENTION` and `WATCH_LIMIT` 16, `PROCESS_CANCELLED` 17, `WATCH_TIMEOUT` 18. If the error wraps another one, the code word of the wrapped error counts too. A code word inside a path, a task id, an artifact reference or a quoted error does not count. Every other failure, `PERMISSION_UNREPRESENTABLE` included, exits with 70. Wrong usage exits with 2.

### Optional foreground Attention watch

An operator can start `agent-loop-runner run TASK --watch` or
`agent-loop-runner resume TASK --watch` to keep the same foreground command
alive after its first `WAITING_FOR_ATTENTION` exit boundary. The command can
continue through up to 16 consecutive Attention boundaries in the same Task,
Run, Contract, and execution plan. Alternatively,
a process manager that encounters an already-open Attention may run
`agent-loop-runner watch TASK --interval-seconds=4 --timeout-seconds=900`
in a **persistent foreground process**. This is an opt-in helper, not a browser
timer, auto-approver, or new execution authority. It starts only if a stage-bound
Attention is currently pending. It reads fresh Loop projections on a bounded
interval and returns `WATCH_TIMEOUT` (exit 18) when the configured wait elapses.
Reaching the 16-boundary bound returns `WATCH_LIMIT` with exit 16
(`WAITING_FOR_ATTENTION`) so process managers can distinguish the open human
Attention from an internal Runner failure.
Stop it with the terminal/process manager; it has no independent background lifecycle.

The watcher has one total monotonic timeout across all waits. It refuses a
changed Task/Run/Contract/plan/candidate, a different Attention ID, and a
cleared Attention without an observable stage/attempt change. A normal
resolution advances the attempt; review-change resolution may route to another
stage. `run --watch` and `resume --watch` preserve the exact pending Loop
projection from Runner's locked interruption, including an Attention that was
resolved immediately before watcher handoff. The watcher **never** resumes
after the configured deadline. Once Loop exposes an authorized new stage, it
passes the accepted projection to Runner's **locked expected-owner resume**,
which rejects any changed Run, Contract, plan, stage, attempt or candidate
before preparation or provider invocation. If that stage raises another
Attention, the watcher starts the next bounded wait using the same deadline.
After 16 boundaries it stops with `WATCH_LIMIT` rather than running forever.
Concurrent callers remain protected by Runner's per-task lock. If another actor
completed the Run, no provider is started.
Unreadable projections or stale evidence fail closed rather than being treated as
approval. Multiple overlapping foreground watchers are unnecessary; use one
supervised watcher per task.

No Browser/Agent UI page must remain open for this command to work, but the
process must stay running until resolution or timeout. This does not yet provide an unattended multi-task service or watcher
creation without explicit `--watch` opt-in.

## Abandoning a stale attempt

If the Runner itself is killed (for example `kill -9`) after it recorded `process_started` and before it recorded the process exit, the journal holds an attempt with no exit evidence. `run` and `resume` then fail closed with `PROCESS_FAILED: incomplete prior process observation requires operator evidence`, and `cancel` fails with `owned process identity is stale` because there is no live process left to signal.

`agent-loop-runner abandon TASK --by <actor> --reason <text>` is the explicit operator step that supplies that evidence. It takes the per-task execution lock and then requires all of the following, otherwise it fails closed with `PROCESS_FAILED` and leaves the journal byte-identical:

- the attempt is `process_started` and unchanged since it was read;
- a non-empty actor (at most 200 bytes) and a reason (at most 1000 bytes) are given; Runner never inspects whether the actor looks human;
- the recorded process identity is **provably gone**: the pid no longer exists, or it now belongs to a process with a different fingerprint (pid reuse), **and** nothing is left in the provider's process group (the provider runs as its own group leader, so a child can outlive it; a group with live members is refused and must be stopped first, because `cancel` only works while the leader is alive). A process that is still running is refused with a pointer to `cancel`; an identity that cannot be inspected on this platform, or a record without pid and fingerprint, is refused because gone-ness cannot be proven.

On success the attempt keeps its Run, Contract revision, plan digest, stage, attempt and submission id, becomes `cancelled` with no stage result and no completion envelope, and its process evidence gains `abandoned_by`, `abandoned_reason` and `abandoned_at`. In this mode `abandon` never starts a provider, submits a result or talks to `agent-loop`; Loop's projection stays authoritative and unchanged.

### Abandoning a result that agent-loop keeps refusing

A second case has the same dead end. Runner journals a stage result as `result_persisted` before it submits it. If `agent-loop` refuses that result, every `resume` replays it and is refused again. One example since 0.1.14 is a non-review stage that sends `observations`, which only a passing review may carry. `cancel` has no process to signal, and `cleanup` refuses unreconciled evidence.

For a `result_persisted` attempt, `agent-loop-runner abandon TASK --by <actor> --reason <text>`:

- requires that `agent-loop`'s projection still expects exactly this attempt: the same Run, Contract revision, plan digest, stage and attempt. If only the stage or attempt moved on, it fails `STALE_RUN`, and `resume` reconciles it. If the Run, Contract revision or plan changed, it also fails `STALE_RUN`; then `cleanup` is the exit, as described under [Retiring a superseded result](#retiring-a-superseded-result);
- under the execution lock and the journal lock, checks that the persisted result is unchanged, then **resubmits it once**. This is the only case in which `abandon` talks to `agent-loop`;
- if `agent-loop` **accepts** it, records `reconciled_accepted` and abandons nothing. Check the printed status, not only the exit code;
- if `agent-loop` **refuses** it, records `cancelled`. The persisted result stays as evidence. The process evidence gains `abandoned_by`, `abandoned_reason`, `abandoned_at` and `abandoned_owner_refusal`, which holds Loop's message (at most 1000 bytes).

Runner never interprets a refusal from its message. Only agent-loop's typed `StageResultRejected`, its definitive refusal of that exact result, counts. Any other error propagates, and the result stays `result_persisted` with nothing cancelled: an I/O or lock failure, an open Attention, or a persisted result Runner cannot restore. On a refusal nothing changes for `agent-loop` and its current stage stays where it was; an accepted resubmission advances it like any accepted result.

The exit after `cancelled`:
1. `resume` refuses with `PROCESS_CANCELLED` and never resubmits the retained result.
2. Inspect the Run worktree (`git -C <worktree> status` and `diff`). Keep anything you need elsewhere, then discard its changes. `cleanup` refuses a dirty worktree.
3. Run `cleanup`. It removes the worktree and the record.
4. Run `run`. The current stage then starts from a fresh attempt in a fresh worktree from the Contract base, and Loop's projection decides which stage that is. If Loop's current stage depends on a candidate that existed only in the discarded worktree, the next step is an owner decision in `agent-loop`, such as retiring the Run or re-planning it.

`abandon` is not the last step. `cleanup` then retires the record and the worktree **only if the worktree is clean**. A provider that outlived the Runner may have left edits behind; `cleanup` keeps refusing a dirty worktree (`Refusing to remove dirty Run workspace`), so inspect it (`git -C <worktree> status` and `diff`), keep or discard the changes yourself, then run `cleanup`. After `cleanup` the stage can be run again from a fresh attempt, with Loop's projection deciding which stage that is.

## The `controls` projection is a snapshot

`agent-loop-runner status TASK` reports `controls.run`, `controls.resume` and `controls.cancel`. They are read-only projections: `status` never signals a process, writes the journal or resolves anything. `controls.cancel` is `true` only when `cancel` could signal the recorded provider right now, using the same check `cancel` itself performs: the attempt is `process_started`, the recorded pid exists and still has the recorded fingerprint (so a vanished or reused pid does not count), the platform supports process groups, and the pid leads its own process group. Otherwise it is `false`, including when the identity cannot be inspected.

The value is a snapshot, not a guarantee: the process can exit, or the Runner can start or stop, between reading `status` and acting on it, and `cancel` re-checks everything and fails closed. For a process that is already gone, `cancel` is not available; use [`abandon`](#abandoning-a-stale-attempt).

### Retiring a superseded result

A `result_persisted` record can outlive its Run: agent-loop approved a new Contract revision, started a new Run or replanned before the journalled result was accepted. `resume` and `abandon` then stop with `STALE_RUN`, because the result belongs to a Run agent-loop no longer expects. `cleanup TASK` retires such a record:

- under the execution lock it reads agent-loop's projection. If the projection still names the record's Run, Contract revision and plan digest, `cleanup` refuses with `STALE_WORKSPACE` as before; `resume` or `abandon` applies. If the projection cannot be read, `cleanup` fails and keeps the record;
- it removes the Run worktree, which it still refuses when the worktree has changes;
- it writes the unchanged record, together with the projection's Run, Contract revision and plan digest, to `.agent-loop-runner/runtime/retired/`, and only then removes the record.

The retired copy is Runner-private evidence. Runner never submits the stale result. Reading the projection is the same call `status` and `run` make: if the superseding Run's plan or execution state is not prepared yet, agent-loop prepares it, and that can happen before `cleanup` refuses a dirty worktree. Nothing else changes for agent-loop.
