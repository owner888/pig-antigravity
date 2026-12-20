# pig-antigravity

A pure-PHP port of [pi-antigravity v0.17.0](https://github.com/Rahularya01/pi-antigravity/releases/tag/v0.17.0). It registers `antigravity` as a **model Provider** in pig, but the unmodified official Antigravity CLI (`agy acp`) runs the agent loop. pig does not use a Google OAuth token or send requests to Antigravity's internal endpoints.

The [Antigravity terms, §6](https://antigravity.google/terms/) allow a third-party UI for the unmodified official Agent through ACP. They do not allow reusing Antigravity credentials outside that runtime or turning the Agent into a raw inference proxy. This is not a guarantee against suspension. Existing suspensions must be appealed through Google. Use the Gemini API or Vertex AI for direct model inference.

## Requirements and install

- pig 2.0.68 or newer and its current extension API.
- The [official Antigravity CLI](https://antigravity.google/docs/cli/acp/) available on `PATH`.

```sh
pig install git:github.com/owner888/pig-antigravity
agy login
```

Restart pig or run `/reload` after updating. `/login antigravity` and `/antigravity.acp login` also delegate to `agy acp --login`. Run `/antigravity.models` or `/antigravity.refresh`, then select `/model antigravity/<model-id>`. Set thinking with `/thinking` or the model picker. A working `agy` sign-in is needed even if pig already has an old Antigravity login.

Prices in the model picker are API list-price estimates, not charges against your Antigravity subscription.

The extension registers a Provider; [`pig-agy`](https://github.com/owner888/pig-agy) instead offers an external Agent choice that owns the whole pig conversation. Use one entry point for a given conversation. The Provider keeps an ACP session across turns and tool rounds and loads its saved session on resume. If loading fails, it stops and retains the binding; retry or explicitly run `/antigravity.acp reset` to start a new conversation. If ACP needs a fresh session after a branch or model switch, the extension sends a bounded handoff of prior user and assistant text; it does not replay pig's system prompt or tool results.

ACP can request pig's active tools over an authenticated, per-session loopback MCP bridge. Tool calls go through the native pig runner, including validation, hooks and rendering. Native Antigravity tools still run in `agy`; pig shows status-only tool cards in terminal and web transcripts without recording raw arguments or output. Each pig tool keeps its own card, not a duplicate ACP observation. Approvals are interactive by default and are denied in headless mode unless explicitly configured. Registered MCP servers are forwarded to the official Agent.

With pig 2.0.81 or newer, confirming deletion of a local JSONL session also deletes its explicitly
linked Antigravity conversations through the official CLI. Both the pig session ID and its
canonical file path must match, so deleting a fork or an imported copy cannot delete the
original conversation. External deletion can be permanent even when pig moves its local file
to the trash. If official cleanup fails, pig keeps the local session so you can retry. Links
saved before v0.17.3 still resume but are not deleted automatically.

## Commands

Run `/handoff` **before** switching models to ask the current model to write a short `handoff.md`.
Review the note, select the next model with `/model`, then ask it to read the file. This is a pig
prompt template, not an automatic transfer to Antigravity. Disable it with `--no-prompt-templates`
for the run.

| Command | Purpose |
| --- | --- |
| `/antigravity.acp [status]` | Show ACP status, active model, thinking, mode, session and reported context usage. |
| `/antigravity.acp mode <default\|accept-edits\|auto\|plan>` | Change the ACP permission mode. |
| `/antigravity.acp auto-approve <on\|off>` | Toggle automatic native permission approval. Off by default. |
| `/antigravity.acp commands` / `run /<command> [args]` | List official commands and skills or send one to the selected Antigravity Agent. |
| `/antigravity.acp reset` / `login` | Forget the current ACP binding or launch the official login. |
| `/antigravity.models` / `/antigravity.refresh` | List advertised models and thinking levels or refresh the persisted catalogue. |
| `/antigravity.usage` | Show quota via `agy usage` and the current ACP context usage when reported. pig's `/usage` and the web Usage panel still show subscription quota only. |
| `/antigravity.credits [on\|off]` | Read or explicitly change `useG1Credits` in the official `~/.gemini/antigravity-cli/settings.json`. The extension never enables it automatically. |
| `/antigravity.search [--thinking] [--url <url>] <query>` | Search via official ACP. Repeat `--url` to add focus URLs. |
| `/antigravity.image [--ratio X:Y] [--path file] <prompt>` | Generate via official ACP. Defaults to `.pig/generated-images/` in the project. |
| `/antigravity.fetch [--raw] <url>` | Read a public HTTP(S) page directly; no model or Google crawler request. |
| `/antigravity.doctor` | Show sanitized local ACP diagnostics. |

`google_search`, `generate_image` and `read_url_content` are optional tools. Search and image commands share a scoped, idle-reaped helper, also used by the tools on other providers. In an Antigravity turn, `agy` uses its own `search_web` and `image-generator` with no extra helper prompt. `generate_image` accepts up to four project-relative `referenceImages`. The page reader checks the IP on every hop, connects only to that checked address, and saves oversized output in a private temp file.

## Configuration

Set these environment variables before running pig. The old `NOAGY_` prefix is also accepted in place of `ANTIGRAVITY_`.

| Variable | Default and effect |
| --- | --- |
| `ANTIGRAVITY_ACP_BIN` | `agy` on `PATH`, then `~/.local/bin/agy`; override the executable. |
| `ANTIGRAVITY_ACP_MODE` | `default`; alternative modes are `accept-edits`, `auto` and `plan`. |
| `ANTIGRAVITY_ACP_AUTO_APPROVE` | Off. Set to `1` to auto-approve native permissions. `ANTIGRAVITY_ACP_DANGEROUSLY_SKIP_PERMISSIONS` is an alias. |
| `ANTIGRAVITY_ACP_SANDBOX` | Off unless set to `1`; the scoped helper always requests the official sandbox. |
| `ANTIGRAVITY_ACP_ADD_DIRS` | Unset; a system path-delimiter-separated list of extra workspace directories. |
| `ANTIGRAVITY_NO_EXTRA_TOOLS` | Set to `1` to disable all three tools, not their commands. |
| `ANTIGRAVITY_NO_SEARCH_TOOL`, `ANTIGRAVITY_NO_IMAGE_TOOL`, `ANTIGRAVITY_NO_FETCH_TOOL` | Set to `1` to disable an individual tool. |
| `ANTIGRAVITY_DEFER_TOOLS` | Off; `1` registers the extra tools as deferred. |
| `ANTIGRAVITY_WEB_FETCH_MAX_CHARS` | `60000`; longer reader output spills to a private temporary file. |

## Upgrading from the direct-HTTP extension

Stop old pig sessions and upgrade or disable any other extension that still uses Antigravity OAuth directly. Reauthenticate with `agy login`. `/antigravity.accounts`, account migration/rotation, daily 429 settings, OAuth client overrides and private endpoint overrides have no ACP equivalents. Manage accounts, API keys and Enterprise sign-in in `agy` itself. The old model cache is not used. The old Antigravity path in `pig-gemini-video` requires the retired wire client; use that package's Gemini API key path instead.

## Validation

The ACP tests run against a synthetic subprocess; they do not use your official sign-in:

```sh
PIG_DIR=../pig ../pig/vendor/bin/phpunit -c phpunit.xml --filter 'AcpTest|AntigravityExtensionTest'
```

[MIT](LICENSE)
