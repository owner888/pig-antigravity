# pig-antigravity

Pure PHP port of `Rahularya01/pi-antigravity`. Read upstream `main` before changing behavior.
This is a pig **Provider** backed by the official Antigravity harness, not a raw model API.
`pig-agy` is a separate package and owns its own external-Agent integration.

- Strictly ACP-only. Login, discovery, usage, chat, search and image generation use the official
  `agy` executable. No Google credentials, private HTTP endpoints, OAuth clients, account selection,
  quota-wall failover or header imitation. The compatibility marker is not an access token.
- `src/Acp/` follows upstream `src/acp/`, using the existing pig stdio/JSON-RPC transport,
  assistant message builder, main agent tool runner, usage UI and model refresh/store.
- Host tools go through a session-scoped, bearer-authenticated loopback MCP bridge into pig's
  ordinary tool loop. Never execute a tool or render its result directly from the HTTP handler.
  Keep one ACP prompt suspended across native tool rounds and return real tool results by call ID.
- Unlike upstream's working status, native agy tool observations use pig's durable display-only
  cards, as the developer requested. Never store raw arguments or results from an observation and
  never draw a second card for a host-bridge tool.
- Manage modes and permission replies through ACP. Reject unsolicited permission requests and
  never synthesize a choice not offered by the Agent. Turning off auto-approve must also revoke
  any subprocess launch-time permission bypass.
- A cold ACP session may receive upstream's bounded history handoff. Do not replay the system
  prompt, tool results or arbitrary extension messages.
- Unlike upstream, a failed `session/load` retains the binding and stops. Start a new ACP session
  only after the user explicitly resets that binding.
- ACP context usage is the official `usage_update` for the current ACP session. Keep it separate
  from quota pools and per-turn usage, and do not estimate it or trigger automatic compaction.
- Linked deletion uses pig's confirmed local-session deletion hook and official `agy conversations
  clean` only for complete IDs owned by that pig session's ID and canonical file path. Legacy
  bindings can resume but never gain deletion authority. Do not use broad cleanup or delete on close.
- `/handoff` is a pig prompt template added at the developer's request. It asks the current
  model to write a local note; it must not switch models, forward history, or start an ACP session.
- Search and image slash commands share an idle-reaped, sandboxed helper. It receives no host
  tools or registered MCP servers and approves only its task's native tools.
- The reader fetches public pages directly without using `agy` or any crawler. Validate every
  redirect, connect to the verified IP, preserve TLS name checks, and bound time and bytes.
  Reuse the existing DOM and Turndown port. Saved pages are private. Non-public URL targets and
  image outputs outside the project or the CLI's artifact directories are refused.
- Credit overages are changed only by an explicit idle command and only in the user's official
  CLI settings. Preserve other settings. Do not read project settings to decide whether to spend.
- Keep the bilingual READMEs in sync and record changes in `CHANGELOG.md` under `## Unreleased`.
- No new Composer dependencies. `extensions/pig-antigravity.php` retains the package name and
  autoloads the runtime files for git installs. Do not export the obsolete wire client's classes.
- Keep private paths and account information out of the repository. Refer to "the developer".
- Tests use a synthetic CLI, never a real account. Use `PIG_DIR` for the pig checkout and run
  only relevant tests. Do not commit, tag or push without the developer's approval.
