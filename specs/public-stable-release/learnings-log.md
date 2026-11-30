# Learning candidates: FEAT-0001
Raw log written during /build. Reviewed by /retro. Not read by other features.

| When | Task | Source | Observation |
|---|---|---|---|
| 2026-11-30 | T1 | implementer [LEARNING] | `git archive HEAD` reads `.gitattributes` from the commit; check uncommitted export rules with `--worktree-attributes` and repeat plainly after the commit. |
| 2026-11-30 | T1 | implementer surprise | `.drafts/` copies keep the old repository URL (by design, never edited); T9's consistency check must exclude them. |
