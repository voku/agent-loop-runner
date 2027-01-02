# Changelog

## [Unreleased]

## [0.3.3] - 2027-01-02

### Added

- `agent-loop-runner --version` prints the installed version.

### Fixed

- `doctor` now fails (exit code 15) when the `git` program is missing, or when the directory is no Git repository, not its root, or has no commit, because every run needs a Git worktree. Before, it ended with 0. The new key `git_worktrees` is `available` or one line that says what to do.
- `No Contract exists for task X.` now also says that the task needs an approved Contract, with the command `vendor/bin/agent-loop enter X`. The README quick start says it too.
- `help` and `--help` now print the command list to stdout and end with 0. Before, they printed one usage line to stderr and ended with 2. A call without a command still does that.

## [0.3.2] - 2026-12-31

### Changed

- Accepts `voku/agent-loop` 0.29 as well as 0.27 and 0.28.

## [0.3.1] - 2026-12-31

### Changed

- Accepts `voku/agent-loop` 0.28 as well as 0.27.

## [0.3.0] - 2026-12-31

### Changed

- **Breaking:** Requires `voku/agent-loop` `^0.27.0` (was `^0.26.0`), which no longer installs `voku/agent-edit`. If your project uses `agent-loop edit`, run `composer require --dev voku/agent-edit` once. The runner itself does not use it.

## [0.2.1] - 2026-12-30

### Changed

- Requires `voku/agent-loop` `^0.26.0` (was `^0.25.0`). With it, a card that a named human moves from a lane of work to BLOCKED pauses its task.

## [0.2.0] - 2026-12-30

### Changed

- Requires `voku/agent-loop` `^0.25.0` (was `^0.24.0`) and `voku/agent-recall-compiler` `^0.32.0` (was `^0.31.3`). agent-loop no longer reads the files of earlier versions: after the update run `vendor/bin/agent-loop setup migrate` once in your project.

### Removed

- The runtime journal reads only its current schema, version 2. Version 1 was never part of a release: 0.1.0 already wrote version 2.

## [0.1.29] - 2026-12-28

### Changed

- Requires `voku/agent-recall-compiler` `^0.31.3` directly, because the runner uses its `BlindSpotFinding`. agent-loop already installs it, so nothing changes for your project.

## [0.1.28] - 2026-12-25

### Changed

- Requires `voku/agent-loop` `^0.24.0` (was `^0.23.2`). The code of the runner does not change. Two changes in agent-loop can affect your project:
  - `agent-loop quick` prints a short context for the fix. Only if a script of yours reads `context.lines` from its JSON answer: add `--details` to get the former lines.
  - `githooks.json` always stays in `.agent-loop/`, also when `paths.state_root` moves the state folder. Only if your project sets `paths.state_root`: `workflow_hooks` in a `githooks.json` in the moved folder no longer run and there is no message about it, so move them to `.agent-loop/githooks.json` and run `vendor/bin/agent-loop githooks trust`.

## [0.1.26] - 2026-12-24

### Changed

- Requires `voku/agent-loop` `^0.23.2` (was `^0.23.0`): two agents that claim the same session at the same moment can no longer both be told that they own it, and project text in a stage prompt can no longer pass for a part of the prompt.

## [0.1.25] - 2026-12-22

### Fixed

- A refused completion marker no longer leaves the attempt looking like a running process. The runner recorded the end of the process only after it had accepted the marker, so after `INVALID_STAGE_RESULT` the attempt stayed `process_started` and needed `abandon` before `cleanup`. Now it is `process_exited`, as after a timeout or a failed process, and `cleanup` is enough. The refusal of a later `run` or `resume` names that step. An attempt that an older version left in `process_started` still needs `abandon`.

## [0.1.24] - 2026-12-22

### Fixed

- The exit code now follows the code word at the start of the error message, or of the error that it wraps. Before, a code word anywhere in the message counted, so a missing artifact `docs/HOST_UNAVAILABLE.md` ended with 10 instead of 13, and `status STALE_1` for an unknown task ended with 14 instead of 70. `docs/execution-model.md` now lists the exit codes.
- A completion marker with a repeated member name inside a finding is now refused with `INVALID_STAGE_RESULT`, as it already was at the top level. Before, the last value silently won, so a finding with `"severity":"FAIL","severity":"INFO"` could pass as `INFO`.

## [0.1.23] - 2026-12-22

### Changed

- Requires `voku/agent-loop` `^0.23.0` (was `^0.22.0`). Version 0.23.0 renames commands, for example `init` to `setup`, and does not continue unfinished tasks last used before 0.20.108; its `UPGRADING.md` lists what to change. The runner uses its PHP classes and calls none of the renamed commands.

## [0.1.22] - 2026-12-22

### Changed

- Requires `voku/agent-loop` `^0.22.0` (was `^0.21.74`). Version 0.22.0 gives shorter JSON answers and needs fewer steps to finish a task. The runner uses its PHP classes and does not read those answers.

## [0.1.21] - 2026-12-22

### Changed

- Requires `voku/agent-loop` `^0.21.74` (was `^0.21.70`). With a current code map, `enter` and `finish` of agent-loop 0.21.74 compare the indexed files with it less often, and reading a task's state no longer hashes the whole search index. The lock now also carries `voku/agent-learning` 0.27.1 and `voku/agent-recall-compiler` 0.31.2, which agent-loop 0.21.74 requires.

## [0.1.20] - 2026-12-22

### Changed

- Requires `voku/agent-loop` `^0.21.70` (was `^0.21.49`). `workflow history` of agent-loop 0.21.70 also shows the review rounds of a replaced Contract revision and who resolved an Attention.

## [0.1.19] - 2026-12-16

### Changed

- Requires `voku/agent-loop` `^0.21.49` (was `^0.21.47`); the lock now also carries `voku/agent-skills` 0.3.3, which agent-loop 0.21.49 requires. agent-loop 0.21.49 makes `quick` report Contract scope that the map does not index as `quick.scope_not_indexed`, as `enter` does.

## [0.1.18] - 2026-12-16

### Added

- The completion marker accepts the typed review findings that agent-loop 0.21.47 asks review stages for (`"findings":[...]`, Recall `BlindSpotFinding` shape) and the optional `observations` key, and passes the findings to the stage result. Each finding is checked with agent-loop's `StageResult::findingFromArray()`; a malformed one, or more than `StageResult::MAX_FINDINGS`, makes the envelope invalid. Findings round-trip through the runtime journal and persisted stage results; a malformed persisted finding fails closed. Without this, a runner rejected every review marker printed by agent-loop 0.21.47, whose template includes `"findings":[]`.

### Changed

- Requires `voku/agent-loop` `^0.21.47` (was `^0.21.1`).

## [0.1.17] - 2026-12-15

### Added

- `doctor` now warns when the installed Composer packages drift from `composer.lock` (#144). It compares each locked package's version and source reference with `vendor/composer/installed.json` (honouring `config.vendor-dir` and `--no-dev` installs) and reports `ok`, `drift` with bounded lists of missing, changed and unexpected packages, `not_installed`, `no_lock` or `not_inspectable`. Like the validation check, it is advisory: it installs nothing and never changes the exit code. Before this, a checkout after a branch switch could run validation against a stale `vendor/` without any warning.

### Fixed

- The README Requirements table now states the `voku/agent-loop` `^0.21.1` constraint that `composer.json` requires, instead of the stale `^0.20.45`. A unit test (`tests/Unit/ReadmeRequirementsTest.php`) fails whenever the two disagree again.

## [0.1.16] - 2026-11-29

### Fixed

- `cleanup` now retires a `result_persisted` record whose Run agent-loop has superseded (#129). Before, after a new Contract revision, Run or plan, neither `resume`, `abandon` nor `cleanup` accepted such a record, and the task stayed pinned to the retired Run. `cleanup` accepts it only after agent-loop's fresh projection names a different Run, Contract revision or plan digest. It still refuses a dirty Run worktree, and it fails closed when the projection cannot be read. The record is copied unchanged, with the superseding identity, to `.agent-loop-runner/runtime/retired/` before it is removed. The stale result is never submitted. A record of the current Run is still refused.

### Tests

- An end-to-end test now drives the whole review-observation path through agent-loop's real `finish` (voku/agent-loop#1120), on agent-loop 0.21.2 and with the real Recall compile:
  - the released review prompt offers the `observations` marker field, and a non-review stage is not offered it;
  - a correctness reviewer's observation survives a crash after its result is persisted, and is resubmitted on `resume`;
  - after the candidate is adopted and the review acknowledged, `finish` refuses `no_durable_learning` and names the observation, then closes with `follow_up_required`.

  A negative control runs the identical Run without an observation and closes it as `no_durable_learning`. If observations are dropped on restore or on the live path, the test fails: `finish` would otherwise close the Run silently.
- The dev lock moves to `voku/agent-loop` 0.21.2. The `^0.21.1` requirement is unchanged.

## [0.1.15] - 2026-11-29

### Changed

- Requires `voku/agent-loop` `^0.21.1`, the first release with the typed `StageResultRejected` refusal that `abandon` relies on. Its lock no longer contains `voku/agent-decision`, because agent-loop 0.21.0 removed that dependency.

### Fixed

- `abandon` now has a way out for a journalled result that agent-loop keeps refusing (voku/agent-loop#1120 review follow-up). Before, a `result_persisted` attempt whose result agent-loop refused (for example, observations sent from a non-review stage since 0.1.14) was replayed and refused on every `resume`, and neither `abandon` nor `cleanup` accepted it. `abandon` now accepts such an attempt only while agent-loop still expects that exact Run, Contract revision, plan, stage and attempt. Under the Runner lock it resubmits the persisted result once. If agent-loop refuses it again, the attempt becomes `cancelled` with the operator's actor and reason, and the persisted result stays in the journal as evidence. If agent-loop accepts it, the attempt is reconciled and nothing is abandoned. Runner does not interpret the refusal. On a refusal nothing changes for agent-loop and its stage stays where it was; an accepted resubmission advances it as any accepted result would. `cleanup` keeps its existing rules, so a dirty Run worktree is still refused. An explicit `"observations": null` in a persisted stage result is now refused as invalid instead of read as none. Persisted-result restoring moved into `PersistedStageResult`, shared by restart and `abandon`. The `cancelled` record also keeps Loop's refusal text, at most 1000 bytes, as `abandoned_owner_refusal`. Limits:
  - Only agent-loop's typed `StageResultRejected` (agent-loop 0.21.1 and later) counts as a refusal. Any other error leaves the result persisted and nothing cancelled, including an I/O failure, a lock problem, an open Attention or a restore error.
  - After `cancelled`, `resume` refuses with `PROCESS_CANCELLED` and never resubmits the retained result. The exit is to inspect and discard the Run worktree's changes, then `cleanup`, then `run`, as `docs/execution-model.md` describes.

## [0.1.14] - 2026-11-29

### Fixed

- Runner can now transport a passing review's non-blocking observations to agent-loop (voku/agent-loop#1120). The completion marker accepts an optional `observations` list of strings next to its four fields. `ExecutionCoordinator` passes the list to `StageResult`, and both the journal's completion envelope and the persisted stage result keep it, so a restart at any durable boundary submits it too. Before, the parser refused a fifth key and the coordinator built every `StageResult` without observations, so a reviewer could not hand finish anything to route to Learning. The list uses agent-loop's `StageResult::MAX_OBSERVATIONS` and `MAX_OBSERVATION_BYTES` bounds. Whether a stage may carry observations stays agent-loop's decision: it accepts them only from a passing review stage and refuses them anywhere else. A four-field marker parses exactly as before, and an envelope without observations is journalled in the earlier four-field shape. agent-loop's review prompt does not yet tell a Runner-driven reviewer about the field; that change is agent-loop's and follows this release.

## [0.1.13] - 2026-11-28

### Added

- `RunnerControlService::observeStatus(string $taskId): ?RunnerStatus` is a read-only status for hosts that render on GET. It reads agent-loop's `ExecutionGateway::observeProjection()` and never prepares an ExecutionPlan or ExecutionState. It returns null when agent-loop has nothing prepared, and is otherwise equal to `status()`. Controls still go through `status()`. Before, a page that showed Run, Resume or Cancel could only call `status()`, which created missing execution artifacts on every view (voku/agent-ui#189).

### Changed

- Requires `voku/agent-loop` `^0.20.111`, the first release with `observeProjection()`.

## [0.1.12] - 2026-11-19

### Changed

- `RunnerControlService::observedAttempt()` documents its freshness contract: the journal attempt may belong to a retired Run, a superseded Contract revision or an older plan. Its run id, Contract revision and plan digest must match agent-loop's current execution before it is shown as current execution, and stage and attempt as well before it is shown as the attempt Loop currently expects (#102, #104).

### Tests

- Prove `observedAttempt()` leaves a fresh project byte-identical and creates no `.agent-loop-runner/` state, lock or temp file (#102, #104).

### Dependencies

- Lock the released `voku/agent-loop` 0.20.97 stack (#103); the `^0.20.69` requirement is unchanged.

## [0.1.11] - 2026-11-18

### Added

- `RunnerControlService::observedAttempt(string $taskId): ?RuntimeAttempt`: read-only access to the persisted Runner journal observation for a task. It never asks Loop to prepare ExecutionPlan/ExecutionState and grants no run, resume or cancel authority. It gives no freshness guarantee against current Loop authority, so consumers must compare run id, Contract revision and plan digest before showing it as current (#94).
- The opt-in foreground `--watch` flow now continues across repeated Loop-owned Attention boundaries, re-reading Loop projections and using one absolute deadline, and stops with `WAITING_FOR_ATTENTION` after 16 boundaries (#97).

### Fixed

- A Runner journal observation recorded for a different task is rejected as corrupt instead of being returned (#94).

### Dependencies

- Lock the released `voku/agent-loop` 0.20.96 stack and PHPStan 2.3.6 / PHPUnit 12.5.44 tooling; the `^0.20.69` requirement is unchanged.

## [0.1.10] - 2026-11-10

### Fixed

- An active `run` now exits with `PROCESS_CANCELLED` (17) when its provider process is cancelled, including when the provider returns a successful exit after cancellation. The terminal cancellation remains in the Runner journal and no stage result is submitted.
## [0.1.9] - 2026-10-25

### Changed

- Raise the `voku/agent-loop` dependency floor to `^0.20.69` and advance the locked consumer graph, including `voku/agent-learning` 0.18.37, to the released Loop stack.

## [0.1.8] - 2026-10-24

### Changed

- Require `voku/agent-loop ^0.20.68` so Runner consumers receive the security fixes for repository hooks, revision-bound approvals, Recall containment, and external workflow-state roots.
- Update cross-package workflow tests to approve the revision read from Loop and make passing review fixtures cite each changed candidate file, matching Loop's current evidence boundary.

### Fixed

- Reject repository-tracked `.agent-loop-runner/config.json` before reading it. The config can select provider binaries and capacity probes that execute locally with the configured environment, including credentials; untracked operator configuration remains supported.
- The Antigravity adapter no longer adds `--dangerously-skip-permissions` to provider invocations.

### Removed

- Public method `voku\AgentLoopRunner\Workspace\WorkspaceLease::toArray()`, which had no caller in Runner or its consumers.

### Documentation

- `docs/execution-model.md` gains "Adopting a completed candidate", and README quick-start step 5 points to it. After `complete: true` the candidate exists only as uncommitted changes in the Run worktree, and `cleanup` refuses a worktree with changes (exit code `70`), so the documented quick start could not finish. The section gives the exact handoff: copy the candidate into a clean checkout of the base with `git add -A` plus `git diff --cached --binary <base> | git apply --index`, run `agent-loop finish` there, then reset the worktree and run `cleanup`. It also shows how to confirm that the checkout holds the governed candidate tree. Found in a real governed Runner dogfood (voku/agent-loop-runner#65); no behavior change.

## [0.1.7] - 2026-10-20

### Fixed

- A stage result can now cite a file the candidate deleted as evidence: the reference `deleted-file:<path>` is accepted only when the path no longer exists in the candidate workspace and does exist in the governed base commit, and is recorded as a `git-base-file:<path>` observation with the SHA-256 of the base blob. A still-present path, a missing governed base, or a path absent from the base is refused with `INVALID_STAGE_RESULT` (#62).

### Documentation

- `docs/execution-model.md` shows how a Contract declares worktree dependency preparation: list the step that provides dependencies (for example `composer install --no-interaction --no-progress`) as the first validation command. The builder may run it, and the deterministic `verify` stage runs it again in the Run worktree only; a gitignored `vendor/` does not change the candidate identity and the user's checkout is never prepared. Without the step, a `vendor/bin` command exits 127 and the Run stops at Attention. `doctor` inspects each command on its own and still reports `missing_worktree_dependency` for a path an earlier declared command provides (#61).

### Changed

- Require released `voku/agent-loop ^0.20.67`, whose review stages are told that the deterministic `verify` stage executes the Contract's required validation on the exact candidate, so a reviewer without validation permission no longer stops a correct Run at Attention for that alone (voku/agent-loop#813). Refresh the locked dependency graph accordingly.

## [0.1.6] - 2026-10-19

### Documentation

- `docs/execution-model.md` gains an "Attention and recovery" section: `WAITING_FOR_ATTENTION` and exit code 16, the Attention id in stderr and `status` `authority.attention_id`, Attention being resolved by `agent-loop` and never by Runner, and what `run`/`resume` reconcile after an interruption. The README CLI reference links to it. No behavior change.

### Added

- `agent-loop-runner abandon TASK --by <actor> --reason <text>` (voku/agent-loop-runner#45): explicit operator evidence that a recorded provider process no longer exists, for a Run wedged because the Runner was killed while a provider was running. A `process_started` attempt whose recorded identity is provably gone (pid absent or reused, and its process group empty) becomes `cancelled` with `abandoned_by`, `abandoned_reason` and `abandoned_at` in its process evidence, so the existing `cleanup` can retire it. A live, uninspectable or unrecorded identity, a different status, or an empty/oversized actor or reason is refused with the journal unchanged. It never starts a provider, submits a result or calls agent-loop, and a dirty worktree is still refused by `cleanup`. The runtime journal's process metadata allow-list gains only these three string fields.
- `doctor TASK` adds an advisory, read-only `validation` object for the current stage: per declared validation command `ok`, `missing_worktree_dependency` (relative `vendor/` path not tracked in the Contract base commit), or `not_inspectable` (shell syntax is never parsed), plus a note that coverage of mandatory CI gates such as PHPStan is not checked and must be listed in the Contract. `doctor` without a task, exit codes, and stage execution are unchanged; no dependencies are provisioned. `docs/execution-model.md` documents that validation commands must run inside the worktree without undeclared dependencies.
- `doctor` reports a `roles` object mapping every configured role to `<host-id>: available` or `<host-id>: unavailable`, using the same probe as the `host_<id>` keys, so roles whose host cannot run are visible before `run`. Existing keys and the exit code are unchanged.

### Fixed

- The deterministic `verify` stage is now run against the Run worktree that holds the governed candidate (read-only lease, same candidate check as every stage), so Loop executes the Contract's validation commands on the work the builder produced instead of reporting a validation-labelled `pass` without running them. A candidate that fails its declared validation now stops at `WAITING_FOR_ATTENTION` instead of `complete: true`. Requires released `voku/agent-loop ^0.20.65` (voku/agent-loop#802); older Loop releases ignore the workspace argument. The end-to-end fixtures now declare validation they can actually pass (`php -l src/Foo.php`) instead of `composer ci`.
- `status` no longer advertises `controls.cancel` for a process that `cancel` cannot signal (voku/agent-loop-runner#45). The projection only checked that `pid` and `process_fingerprint` were recorded, so a vanished or reused pid, or a process that is not its own process-group leader, still showed `cancel: true` and then failed with "owned process identity is stale". `status` and `cancel` now share one read-only check, `CancellableProcess`; `cancel` keeps its messages and exit codes, and `controls.cancel` remains a snapshot, not a guarantee.
- Headless Claude Code builders can run the Contract's own validation: for stages with `mayMutate`, the `claude` adapter adds one exact `--allowedTools 'Bash(<command>)'` rule per `requiredValidation` command of the approved Contract, next to `acceptEdits`. No wildcard, no bypass mode, no persistent settings. A command that cannot be represented as plain tokens (wildcards, quotes, parentheses, separators, redirections, expansions, commas, double or edge spaces, leading `-`, over 500 characters) fails the stage closed with `PERMISSION_UNREPRESENTABLE` before a process starts. Read-only stages get no Bash rules.
- Headless Claude Code builders can edit their isolated worktree: the `claude` adapter adds `--permission-mode acceptEdits` for stages Loop authorizes to mutate (`mayMutate`). Previously `claude -p` had no permission mode, every edit was refused and the stage came back `blocked`. Read-only stages are unchanged and no permission-bypass flag is introduced.

### Changed

- Require released `voku/agent-loop ^0.20.65` and refresh the locked coordinated dependency graph for candidate-bound deterministic validation.

## [0.1.5] - 2026-09-26

### Added

- Attest agent-loop fresh-context requirements with a bounded opaque `context_id` derived from the observed process PID, start time, and optional `/proc` process fingerprint.
- Preserve context identity across normal restart reconciliation and prove that distinct process attempts yield distinct identities while deliberately reused process identity yields the same identity.
- Require released `voku/agent-loop ^0.20.45` and refresh the locked coordinated dependency graph.

### Changed

- Preserve durable `ProcessStarted` identity evidence for stages that declare `context_id_required`, while leaving unrelated stages on the existing HostAdapter contract.
- Exclude task, Run, stage, role, host label, attempt, and submission identity from the context hash so workflow metadata cannot manufacture a false fresh-context claim.
- Keep the runtime claim deliberately process-level; it does not assert absence of hidden provider/account-global state.

### Validation

- PHP 8.3, 8.4, and 8.5: PHPUnit and PHPStan green.
- Installed-consumer proof green on PHP 8.3 and 8.5, including released dependency resolution, generated-lock replay, and installed Runner doctor.
- Restart, distinct-process, and same-process reuse proofs cover the context-lineage semantics.


## [0.1.4] - 2026-09-21

### Added

- Add configurable provider capacity probes with JSON/text parsing, reset-time observations, and quota-limit detection for coding-agent hosts.
- Route near-limit stages to configured role or host fallbacks, or stop before worktree creation with an explanatory `QUOTA_LIMIT_REACHED` message.
- Add quota enforcement coverage and the `quota-dogfood.php` self-dogfood tool.

### Changed

- Keep provider capacity and fallback decisions in Runner runtime observations without changing `agent-loop` workflow authority.

## [0.1.3] - 2026-09-20

### Added

- Add optional per-role model and reasoning-effort policies for Codex host execution, while keeping workflow authority and execution topology in `agent-loop`.
- Require the released typed `agent-loop 0.20.28` execution-owner API used by the Runner integration proof.
- Keep the exact-owner CI proof aligned with the current released `voku/agent-loop 0.20.29`.

### Fixed

- Refresh the CI exact-owner proof to the currently released `voku/agent-loop 0.20.28`.

## [0.1.2] - 2026-09-13

### Added

- Connect `RunnerControlService::status()` to `RequiredHostPreflight` via `CurrentExecutionStageReader` to gate `run` and `resume` when the exact host required for the current execution stage is missing, stale, or mismatched.
- Model `RequiredHostObservation` containing the required host, availability, and readiness reason.

### Changed

- Require released `voku/agent-loop ^0.20.7` and lock dependencies against the released 0.20.7 VCS tag.
- Allow clean recovery and cleanup of abandoned failed provider executions without corrupting stage state.


## [0.1.1] - 2026-09-05

### Changed

- Allow released `voku/agent-loop ^0.20.0` alongside the already-supported `^0.18.0` and `^0.19.0` lines. No Runner runtime behavior changes; this restores an installable released consumer graph for downstream packages such as `agent-ui` after Loop 0.20.0.

## [0.1.0] - 2026-09-04

### Changed

- Require the coordinated pre-1.0 release set through `voku/agent-loop ^0.19.0`.

### Added

- Add `AgyHostAdapter` supporting Google Antigravity (`agy`) CLI non-interactive execution (`--dangerously-skip-permissions -p`), discovery in `doctor`, and provider smoke testing.
- Add a clean installed-consumer CI proof that installs the Runner from its exact GitHub ref, requires released production dependencies, replays the generated consumer lock, and runs the installed `doctor` command in a fresh Git repository.

### Changed

- Integrate the hardened released `voku/agent-loop ^0.18.0` execution authority contract while preserving Runner-only execution observations, restart reconciliation, candidate/artifact submission, and typed application controls.
- Normalize artifact references in `WorkspaceArtifactObserver` to accept `path:line`, `path:line:col`, and `path:line-range` citations as well as the `workspace-file:` URI prefix without weakening path traversal guards.
- Tolerate model diagnostic `validation_references` in completion envelopes without failing the stage, maintaining the strict invariant that agent stages cannot mint authoritative validation evidence.

### Fixed

- Retire runtime journal records during `cleanup()`, preventing orphaned records from locking reconciliation with `STALE_RUN` after Contract revisions start a new Run.
- Accept UTF-8 BOM-prefixed `.agent-loop-runner/config.json` files before JSON decoding, so editor-created configuration files load consistently.
- Fix static analysis types in `WorkspaceArtifactObserverTest` for `StageOutcome` and non-empty-string artifact reference parameters.
