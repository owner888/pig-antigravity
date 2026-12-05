# pig-antigravity

Google Antigravity for the [pig](https://github.com/owner888/pig) coding agent: Gemini, Claude and GPT-OSS on an Antigravity subscription instead of a metered API key. A PHP port of [pi-antigravity](https://github.com/Rahularya01/pi-antigravity), kept in step with its releases (currently 0.15.0).

[中文](README.zh-CN.md)

## Installation

```bash
pig install git:github.com/owner888/pig-antigravity
```

No Composer dependencies. This checkout requires the upstream registration-options API in pig after 2.0.67, with core-managed OAuth accounts (`Provider::managedAccounts`). The old account file is retained for explicit migration rather than used as a second live credential store.

## Before you use it

This is not an official Google integration. Requests go to Google's Code Assist backend the way the Antigravity CLI sends them, and Google may limit or suspend an account that uses a subscription this way. Use an account you can afford to lose access with.

> [!WARNING]
> Section 6 of the Google Antigravity Additional Terms of Service prohibits using third-party software to access the consumer Antigravity OAuth endpoints, and Google has suspended or disabled consumer accounts for doing so ([pi-antigravity#154](https://github.com/Rahularya01/pi-antigravity/issues/154)). If your account has to stay compliant, use the official `agy` CLI or a licensed Gemini Enterprise setup.

Sign-in uses Google's public Antigravity desktop OAuth client, as pi-antigravity does; nothing has to be set up first. To use your own, set both `ANTIGRAVITY_CLIENT_ID` and `ANTIGRAVITY_CLIENT_SECRET` in the environment, or both `antigravity.clientId` and `antigravity.clientSecret` in pig's `settings.json`.

## Signing in

```
/login antigravity
```

A browser opens and comes back to `localhost:51121/oauth-callback`. Then pick a model:

```bash
pig --model antigravity/gemini-3.8-flash
```

An explicit sign-in with another authorized account keeps the previous account in pig's core account store. Select or remove a named account with pig's shared `/accounts` picker or Web Provider accounts panel. Removing the active account does not choose a successor. A quota or authorization refusal is reported; requests never automatically switch accounts.

### Migrate an existing account store

Stop other sessions and any older account extension first. Run `/antigravity.accounts migrate` in an idle session, then open `/accounts`. It imports recognized inactive accounts once, retains the current `auth.json` credential and newer records, and leaves the old file unchanged as a backup. An old current credential may receive its confirmed account identity without replacing its tokens. Ambiguous identities are refused. If there is no active credential, choose one explicitly. Do not run the old extension against the backup after migration.

Each account may be refused with a 429 at most 5 times a day (local time); after that nothing more is sent on it until the next day, and the turn ends with a message saying so, which is not sent to the model. Set the number in pig's own `~/.pig/agent/settings.json`:

```json
{ "antigravity": { "daily429Limit": 5 } }
```

## What it adds

| | |
| --- | --- |
| **Provider `antigravity`** | The models the deployment advertises for your account, asked for at session start and at most every four hours, filed in `~/.pig/agent/models-store.json`. A thinking level picks the runtime model (`gemini-3.8-flash` at medium is sent as `gemini-3.8-flash-medium`) |
| **Image models** | `gemini-3.1-flash-image` and its fallbacks, through pig's `generateImages` |
| **`generate_image` tool** | Generates an image and saves it under `.pig/generated-images/`, or a path inside the working directory. `referenceImages` sends up to four project-relative PNG, JPEG, WebP or GIF files (10 MB each) beside the prompt |
| **`google_search` tool** | Google Search grounding through the signed-in account: a short evidence brief with sources |
| **`read_url_content` tool** | Reads one public web page through Google's crawler and hands the model Markdown: the page's content without its navigation, with where it came from, how complete the copy is, and whether it looks like a login wall or an empty app shell. No JavaScript is run, PDFs are not read, private and local addresses are refused, and a long page is saved to a private temporary file. Needs PHP's `dom` extension (`apt install php-xml`, `dnf install php-xml`; Homebrew's and the official Docker image's PHP have it) and says so when it is missing |
| **Accounts** | pig's shared `/accounts` picker and Web Provider accounts panel manage the accounts and show their active state and expiry. The quota meters are in pig's Usage panel |

### Commands

| Command | |
| --- | --- |
| `/antigravity.usage` | Quota left in each pool, and when it resets (also under pig's `/usage` and the web Usage panel) |
| `/antigravity.models [all]` | The models in the current catalog |
| `/antigravity.accounts migrate` | Explicitly import the old store; use core `/accounts` for account management |
| `/antigravity.refresh` | Ask the deployment for its catalog now |
| `/antigravity.credits [on\|off]` | The account's Google One AI credit balance, and whether requests may spend it once a quota pool is empty. Off unless enabled; the explicit idle user command saves `useG1Credits` in the extension-owned `~/.pig/agent/antigravity-credits.json` |
| `/antigravity.search [--thinking] [--url <url>] <query>` | Google Search grounding |
| `/antigravity.fetch [--raw] [--path <file>] <url>` | Read a web page the way `read_url_content` does; `--raw` shows what the crawler returned, unconverted; `--path` writes the whole page to a file inside the working directory instead of showing it |
| `/antigravity.image [--ratio <w:h>] [--model <id>] [--path <file>] <prompt>` | Generate an image |
| `/antigravity.doctor` | Diagnostics with secrets removed |

The credit preference is read from disk immediately. Precedence is the existing environment override, the extension-owned preference, legacy user `settings.json` credit fields, then the official CLI settings. A malformed owned preference is disabled. Project settings cannot enable spending. The explicit user command still synchronizes an existing valid official CLI settings file, but never rewrites pig's core settings file.

### Environment

| Variable | |
| --- | --- |
| `ANTIGRAVITY_CLIENT_ID`, `ANTIGRAVITY_CLIENT_SECRET` | Your own OAuth client instead of the built-in one (see above) |
| `ANTIGRAVITY_PROJECT_ID` | The Cloud project id a sign-in is given when Google names none, instead of one derived from the account's email |
| `ANTIGRAVITY_USER_AGENT` | Replaces the Antigravity CLI `User-Agent` requests carry. The backend shows newer models only to newer CLI versions |
| `ANTIGRAVITY_BASE_URL` | One `https://*.googleapis.com` endpoint for the catalog instead of the usual two |
| `ANTIGRAVITY_CATALOG_REFRESH_INTERVAL_MS` | How long a stored catalog is reused (default four hours; `0` asks every time) |
| `ANTIGRAVITY_NO_EXTRA_TOOLS`, `ANTIGRAVITY_NO_SEARCH_TOOL`, `ANTIGRAVITY_NO_FETCH_TOOL`, `ANTIGRAVITY_NO_IMAGE_TOOL` | `1` keeps the tools from being registered; the provider and the slash commands stay |
| `ANTIGRAVITY_WEB_FETCH_MAX_CHARS` | How many characters of a page `read_url_content` returns (default 60000); the rest is in the saved file |
| `ANTIGRAVITY_INLINE_SYSTEM` | Where the system prompt goes. Some consumer endpoints answer a `systemInstruction` over 126 characters with a generic 429, and take the same text inside the conversation at any length, so a longer prompt is moved into the first user message by default. `1`/`true`/`on` always moves it, `0`/`false`/`off` (or `ANTIGRAVITY_PROMPT_GUARD=off`) never does |
| `ANTIGRAVITY_USE_CREDITS` | `1`/`0` turns Google One AI credit overages on or off, over what the settings say |
| `ANTIGRAVITY_LOCATION`, `ANTIGRAVITY_ENTERPRISE_PROJECT`, `ANTIGRAVITY_USER_TIER` | Gemini Enterprise: `eu` or `us` (or `ANTIGRAVITY_ENTERPRISE=1` for `global`) sends chat only to that location's Business AI Code host, with the license's Cloud project id and tier. Nothing falls back to the consumer endpoint, and image generation is refused while it is on |
| `PIG_OFFLINE` | Set: the catalog is never asked for over the network |

## Files

The active sign-in stays in pig's resolved `auth.json`; `auth.json.accounts.json` beside it holds inactive core-managed accounts. `antigravity-accounts.json` is only a legacy import source and is never updated by this extension. Keep or securely dispose of that backup yourself. `models-store.json` holds the catalog. A catalog pi wrote (`~/.pi/agent/models-store.json`) is read when pig has none of its own.

## Development

The tests run against a pig checkout:

```bash
PIG_DIR=~/path/to/pig ~/path/to/pig/vendor/bin/phpunit -c phpunit.xml
```

`PIG_DIR` defaults to a `pig` directory next to this package. `scripts/fetch-antigravity-models.php` prints the built-in fallback tables from the live catalog (it needs a signed-in account, or `--from <saved reply>`).

## License

MIT — see [LICENSE](LICENSE) and [NOTICE](NOTICE).
