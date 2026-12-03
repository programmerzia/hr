# Work

Projects, boards, tasks and task time. Rules and routes: docs/12-projects-upgrade.md.

- `WorkData` builds every Inertia prop of the Work pages.
- `Actions/` hold the writes. `$actorId` is null when System Admin acts (no employee record).
- Timer time comes from attendance (`SetCurrentTask`, `DayState`); hand-typed time from `LogTime` (source `manual`).
