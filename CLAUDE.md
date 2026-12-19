# CLAUDE.md

## Session rule
At the start of every session, invoke the `session-orchestrator` skill and follow it.

## Project overrides for session-orchestrator
- Phase plan: `docs/planning/rebuild-plan-2026-11.md` (M0-M7). Task board: `docs/delivery/task-board.md`. Do not create `docs/phase-*.md`.
- The orchestrator commits each task and then pushes the current branch (required by the user, see AGENTS.md). Never force-push.
- Subagents never commit or push.
- No ClickUp updates in this project unless the user asks.

## Project rules
@AGENTS.md
