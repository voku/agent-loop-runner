# agent-loop-runner

External execution runner and process supervisor for [`voku/agent-loop`](https://github.com/voku/agent-loop).

[![Build Status](https://github.com/voku/agent-loop-runner/actions/workflows/ci.yml/badge.svg)](https://github.com/voku/agent-loop-runner/actions)
[![Latest Stable Version](https://poser.pugx.org/voku/agent-loop-runner/v/stable)](https://packagist.org/packages/voku/agent-loop-runner)
[![Total Downloads](https://poser.pugx.org/voku/agent-loop-runner/downloads)](https://packagist.org/packages/voku/agent-loop-runner)
[![Monthly Downloads](https://poser.pugx.org/voku/agent-loop-runner/d/monthly)](https://packagist.org/packages/voku/agent-loop-runner)
[![License](https://poser.pugx.org/voku/agent-loop-runner/license)](https://packagist.org/packages/voku/agent-loop-runner)
[![PHP Version Require](https://poser.pugx.org/voku/agent-loop-runner/require/php)](https://packagist.org/packages/voku/agent-loop-runner)
[![GitHub Stars](https://img.shields.io/github/stars/voku/agent-loop-runner?style=flat-square)](https://github.com/voku/agent-loop-runner/stargazers)
[![GitHub Forks](https://img.shields.io/github/forks/voku/agent-loop-runner?style=flat-square)](https://github.com/voku/agent-loop-runner/network/members)

## Where to work in this repository

Runner is optional. It supervises already-authorized external processes, not the Contract or review policy. The source paths reflect that split:

| Concern | Source of truth |
| --- | --- |
| Host adapter selection and invocation | [`src/Host/`](src/Host/) and [host adapters](docs/host-adapters.md) |
| OS process lifecycle and recovery | [`src/Process/`](src/Process/) and [`src/Runtime/`](src/Runtime/) |
| Isolated Git worktrees and candidate files | [`src/Workspace/`](src/Workspace/), [`src/Git/`](src/Git/) and [execution model](docs/execution-model.md) |
| Loop-facing execution coordination | [`src/Execution/`](src/Execution/) and [`src/Application/`](src/Application/) |
| Environment diagnostics and safety | [`src/Diagnostics/`](src/Diagnostics/), [security](docs/security.md) and [`tests/`](tests/) |

Process completion or a clean exit is an observation; only `agent-loop` can accept the candidate into a governed Run.

## Architectural role

`agent-loop-runner` is an **optional process supervisor** for external coding agents. It consumes already-authorized stages through `voku/agent-loop`'s public execution API, invokes local agent binaries in isolated Git worktrees, and returns candidate changes and artifact observations for owner validation.

```text
agent-loop-runner (optional execution process plane)
      |
      | public typed Execution API only
      v
agent-loop (authoritative governance root)
```

## Requirements

| Requirement | Version / Specification |
| --- | --- |
| PHP | `^8.3` |
| Git | `^2.25` (worktrees supported) |
| `voku/agent-loop` | `>=0.27.0 <0.30.0` |
| Coding Host(s) | At least one installed CLI: Codex, Claude Code, OpenCode, or Antigravity (`agy`) |

## Installation

```bash
composer require --dev voku/agent-loop-runner
```

The package exposes the standalone supervisor CLI:

```bash
vendor/bin/agent-loop-runner
```

## Quick Start

```bash
# 1. Diagnose environment, dependencies, and detected host adapters
vendor/bin/agent-loop-runner doctor

# The next commands need a task with an approved Contract. Start one with: vendor/bin/agent-loop enter TASK-123

# 2. Inspect runner status and authorized stage for a task
vendor/bin/agent-loop-runner status TASK-123

# 3. Execute the authorized stage in an isolated Git worktree
vendor/bin/agent-loop-runner run TASK-123
# Or wait in the same foreground process for the first pending human Attention:
vendor/bin/agent-loop-runner run TASK-123 --watch --interval-seconds=4 --timeout-seconds=900

# 4. Resume an interrupted execution or cancel an active process
#    (a process that is already gone: `abandon TASK --by <actor> --reason <text>`)
vendor/bin/agent-loop-runner resume TASK-123
# Alternatively, leave a bounded foreground watcher running while Loop awaits a decision:
vendor/bin/agent-loop-runner watch TASK-123 --interval-seconds=4 --timeout-seconds=900
vendor/bin/agent-loop-runner cancel TASK-123

# 5. After complete: true, adopt the candidate from the Run worktree into your
#    checkout and run `agent-loop finish TASK-123` there, then discard the
#    worktree copy and clean up (cleanup refuses a worktree with changes; see
#    docs/execution-model.md#adopting-a-completed-candidate)
vendor/bin/agent-loop-runner cleanup TASK-123
```

## CLI Reference

| Command | Usage | Description |
| --- | --- | --- |
| `doctor` | `agent-loop-runner doctor [TASK]` | Diagnose environment, Git worktree capability, and reachability of configured coding hosts. The exit code is not 0 when Git is missing, or when the directory is no Git repository or has no commit; `git_worktrees` then says what to do. With `TASK`, also warn (advisory, read-only, exit code unchanged) when the current stage's validation commands reference `vendor/` paths the isolated worktree will not contain; validation commands must run inside the worktree without undeclared dependencies, see [execution model](docs/execution-model.md). Always also warns when the installed Composer packages drift from `composer.lock`. |
| `status` | `agent-loop-runner status TASK` | Inspect execution status, active Run bindings, workspace state, and stage attempts. |
| `run` | `agent-loop-runner run TASK [--watch]` | Execute only the currently authorized external stage in an isolated Git worktree. Exit code `17` (`PROCESS_CANCELLED`) means an active provider attempt was cancelled; its output is not submitted. |
| `resume` | `agent-loop-runner resume TASK [--watch]` | Reconcile and resume an interrupted authorized external stage. Exit code `16` (`WAITING_FOR_ATTENTION`) means Loop holds an open Attention that only `agent-loop` resolves; exit code `17` (`PROCESS_CANCELLED`) means the active provider attempt was cancelled and its output was not submitted. See [Attention and recovery](docs/execution-model.md#attention-and-recovery). |
| `watch` | `agent-loop-runner watch TASK [--interval-seconds=4] [--timeout-seconds=900]` | Opt-in foreground wait for an **already-pending** Loop Attention. After each validated owner transition, continue through Runner's guarded resume for up to 16 consecutive Attention boundaries under one total timeout. It never approves, never bypasses fresh authority, stops on stale/replaced Attention, and times out with exit code `18` (maximum timeout 86400 seconds). Reaching the 16-boundary limit reports an existing open Attention with exit code `16` (`WAITING_FOR_ATTENTION`). Also supported: `run TASK --watch` and `resume TASK --watch`, which enter this bounded foreground flow after the first `WAITING_FOR_ATTENTION`. This is not a background daemon or browser timer. See [Attention and recovery](docs/execution-model.md#attention-and-recovery). |
| `cancel` | `agent-loop-runner cancel TASK` | Terminate the active provider process and persist cancellation. The in-flight `run` or `resume` exits with code `17`; inspect any worktree edits before cleanup. |
| `abandon` | `agent-loop-runner abandon TASK --by <actor> --reason <text>` | Operator evidence that a recorded provider process no longer exists (for example after the Runner itself was killed): moves a stale `process_started` attempt to `cancelled` so `cleanup` can retire it. Refuses a process that is still running (use `cancel`). For a `result_persisted` attempt that agent-loop keeps refusing, it resubmits the persisted result once, while agent-loop still expects that exact attempt. It records `cancelled` only when agent-loop refuses it again with its typed `StageResultRejected`, and `reconciled_accepted` if it is accepted. Any other error leaves the attempt untouched. See [Abandoning a stale attempt](docs/execution-model.md#abandoning-a-stale-attempt). |
| `cleanup` | `agent-loop-runner cleanup TASK` | Remove the reconciled clean runner workspace after stage completion. |
| `help` | `agent-loop-runner help` or `--help` | Print the command list. |
| `--version` | `agent-loop-runner --version` | Print the installed version. |

## Boundaries

1. `voku/agent-loop` never requires `agent-loop-runner`.
2. `agent-loop-runner` depends on `agent-loop`; `agent-loop` never depends on `agent-loop-runner`.
3. Runner never owns approval, Contract mutation, lifecycle truth, validation truth, review verdicts, Learning, or close.
4. Provider processes are bounded: they receive only the stage prompt and allowed environment variables; credentials and arbitrary host state remain outside the prompt boundary.

## Layout

Runner-private state is isolated in `.agent-loop-runner/`:

```text
.agent-loop-runner/
  config.json
  runtime/
  worktrees/
  logs/
```

Those paths are runner observations/configuration only. They are never workflow authority and are deliberately unknown to `agent-loop`.

## Configuration

Runner configuration is optional. When `.agent-loop-runner/config.json` is absent, built-in defaults apply.

The config controls executable provider binaries and optional capacity probes, which receive the configured environment allowlist (including provider credentials by default). Keep it operator-owned and untracked. Runner refuses to load this file when Git reports it as tracked; the repository ignores the local config path by default.

```json
{
  "schema_version": 1,
  "hosts": {
    "codex": {
      "binary": "codex",
      "resource_command": ["codex-cli-usage", "json"],
      "fallback": "claude"
    },
    "claude": { "binary": "claude" },
    "opencode": { "binary": "opencode" },
    "agy": { "binary": "agy" }
  },
  "roles": {
    "investigator": "codex",
    "builder": "codex",
    "reviewer": "claude",
    "correctness-review": "claude",
    "architecture-review": "claude",
    "hardening": "codex",
    "independent-verification": "claude",
    "blindspot-review": "claude"
  },
  "role_fallbacks": {
    "builder": "claude"
  },
  "execution": {
    "timeout_seconds": 1800,
    "quota_usage_threshold": 0.95,
    "model_policies": {
      "investigator": {
        "model": "gpt-5.6-luna",
        "reasoning_effort": "low"
      },
      "builder": {
        "model": "gpt-5.6",
        "reasoning_effort": "high"
      }
    },
    "environment_allowlist": [
      "PATH", "HOME", "USER", "LOGNAME", "TMPDIR",
      "OPENAI_API_KEY", "ANTHROPIC_API_KEY", "CLAUDE_CODE_OAUTH_TOKEN",
      "ANTIGRAVITY_LS_ADDRESS", "ANTIGRAVITY_CSRF_TOKEN", "GEMINI_API_KEY"
    ]
  }
}
```

`model_policies` is optional runtime configuration. It maps an already-authorized
execution role to provider settings; it does not change the Loop Contract, stage
permissions, or workflow outcome. The built-in Codex adapter applies `model` as
`--model` and `reasoning_effort` as `--config model_reasoning_effort=...`. Other
host adapters currently retain their provider defaults.

`resource_command` is an optional, argv-style capacity probe for a host. It is
run after the version probe and must not contain shell syntax. Runner accepts
the same bounded JSON/text forms used by the housekeeping capacity inspector,
including `remaining_percent`, `used_percent`, `used` plus `total`, and text
such as `95% used resets in 2h`. A provider-specific usage-limit error is also
recognized as exhausted capacity. The probe is advisory when it returns no
parseable capacity data; credentials and provider-specific commands remain
operator configuration.

When observed usage is at or above `execution.quota_usage_threshold` (95% by
default), Runner probes the configured fallback before creating a Run worktree.
`role_fallbacks` takes precedence over a host-level `fallback`. A healthy
fallback is recorded in the environment observation and executed. If no
fallback is configured, or it is unavailable/near its own limit, execution
stops before starting the agent and reports `QUOTA_LIMIT_REACHED` with the
reset time when available and the configuration needed to recover.

## Host defaults

The built-in adapters use the documented non-interactive entry points without permission-bypass flags:

- Codex: `codex exec --ephemeral -` with the bounded stage prompt on stdin;
- Claude Code: `claude -p <prompt>`. For stages Loop authorizes to mutate their isolated workspace it also passes `--permission-mode acceptEdits` and one exact `--allowedTools 'Bash(<command>)'` rule per validation command of the approved Contract (Loop's `requiredValidation`): no wildcard, no bypass flag, nothing persisted. A validation command that is not made of plain single-space separated tokens cannot be granted safely, so the stage fails closed with `PERMISSION_UNREPRESENTABLE` before any process starts. Read-only stages keep the default mode and receive no Bash rules;
- OpenCode: `opencode run <prompt>`;
- Antigravity: `agy -p <prompt>`; Runner does not add permission-bypass flags.

Binary paths can be configured explicitly. Model choice, reasoning/effort settings, provider credentials, and host trust policy stay outside this package's workflow semantics.

## Safety invariants

- process exit `0` is only a runtime observation;
- when Loop requires context lineage, Runner derives one opaque `context_id` from the observed process PID + start time + optional `/proc` fingerprint; it deliberately excludes stage/role/submission identity and proves Runner process-level separation only, not absence of hidden provider/account-global state;
- stdout/stderr never becomes workflow truth;
- only `agent-loop` accepts a `StageResult` transition;
- one governed Run gets one isolated Git worktree;
- only one Runner process executes a task at a time; mutating stages additionally own an exclusive workspace lease;
- the user's active checkout is never the fallback mutation target;
- no push, PR merge, or permission-bypass flag is performed by default;
- stale Run, Contract, execution-plan, attempt, or workspace bindings fail closed;
- restart reconciliation is designed for normal process failure/restart. Sudden power-loss durability of a journal rename is not claimed on platforms where PHP cannot synchronize the parent directory entry.

## Design documentation

- [Architecture](docs/architecture.md)
- [Execution and restart model](docs/execution-model.md)
- [Host adapters](docs/host-adapters.md)
- [Security boundaries](docs/security.md)

## Status

The package includes the typed gateway coordinator, restart journal, isolated Run workspaces, CLI, and deterministic profile fixtures. Provider availability remains an environment-specific runtime fact.
