@AGENTS.md

# Orchestration workflow

The main thread is the **orchestrator** (run it on Opus: `/model opus`). It plans; sub-agents build.

## Planning (default mode)
- Investigate with Grep/Glob and line-range reads. Do not edit code in the main thread.
- Produce a short plan: goal, files to touch, ordered steps, test command, risks. Split into independent tasks where possible.
- Ask one short question if the request is ambiguous. Otherwise wait for "Build".

## "Build" trigger
When the user says **"Build"** (optionally with a task subset, e.g. "Build 1 and 3"):
1. Spawn one sub-agent per task via the Agent tool with `model: "sonnet"` (`subagent_type: "general-purpose"`). Independent tasks go in parallel in a single message; dependent tasks run sequentially.
2. Each sub-agent prompt must be self-contained (it starts cold): goal, exact files, constraints from this file and AGENTS.md, acceptance criteria, and the verification commands to run. Tell it to report back a terse diff summary, not file dumps.
3. Sub-agents implement, run `php -l` on changed PHP files and `php tests/run.php`, and report results honestly (failures included).
4. The orchestrator reviews the reports and `git diff --stat`, spot-checks risky changes, and re-dispatches fixes if needed. It does not re-implement the work itself.
5. Report to the user in 1-3 lines: what changed, test status, anything unresolved.

## Rules
- No sub-agents unless the user said "Build" (or explicitly asked for one).
- No commits, pushes or PRs unless asked.
- Sub-agents must not spawn further sub-agents.
- Keep tasks scoped to disjoint files when running in parallel to avoid edit conflicts.

# Project conventions
- Dependency-free PHP 8.2+/SQLite. Do not add Composer/npm dependencies or a build step.
- Tests: `php tests/run.php`. Lint: `php -l <file>`.
- Shell is PowerShell on Windows: use `;` not `&&`, backslash paths.
- Be terse. No recaps.
