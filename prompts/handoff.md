---
description: Write a short handoff note for the next model
---
Write a concise `handoff.md` in the current project for a model that cannot see the full conversation or raw tool results. Use the language of the current conversation. Include:

- The goal, key constraints, and decisions already made.
- The current state, relevant project-relative file paths, and any uncommitted changes.
- Checks actually run and their results. Mark anything still unverified.
- The next concrete step and any blockers.

Omit secrets, machine-specific paths, and long logs. If `handoff.md` already exists and is unrelated to this task, ask before replacing it. Do not modify other files, commit, switch models, or send the note elsewhere. Tell the user where you saved it, then stop.
