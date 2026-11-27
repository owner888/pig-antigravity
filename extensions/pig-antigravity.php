<?php

declare(strict_types=1);

/**
 * Antigravity — Gemini 3, Claude and GPT-OSS on a Google subscription, through Code Assist.
 *
 * pi removed this provider from its core in 0.71 and the community rebuilt it as an extension
 * (`Rahularya01/pi-antigravity`); pig did the same move, first as a bundled extension and then as
 * this package. Nothing about this provider is in pig: the protocol (`AntigravityApi`), the
 * sign-in (`AntigravityOauth`), the model routing (`Routing`), the model table (`Models`), the
 * several-accounts store (`Accounts`), the catalogue pi keeps on disk (`Catalog`), quota
 * (`QuotaClient`) and image generation (`ImageGenerator`) all live in `src/` and reach the
 * core through `ExtensionApi::registerProvider()` and the hooks below.
 *
 * What the core gives it, and why each is a hook and not a special case:
 *
 * - **`registerProvider()`** puts the models in the registry, the protocol behind
 *   `Api::Extension`, the image models behind `ImageApi::Extension` (`ImageGenerator`, so
 *   codemode's `$models->generateImages()` reaches them like any image model), and the sign-in in
 *   `/login`'s list. Install the extension and `--model antigravity/gemini-3.8-flash` works; remove
 *   it and the name means nothing.
 * - **`Auth::useSecondStore()`** is where `antigravity-accounts.json` meets `auth.json`: the
 *   session reads the active account when `auth.json` has none, and tells the store about a
 *   renewal so the extension's copy of a token does not go stale.
 * - **The 429 failover** is the protocol's own, as pi-antigravity has it: a quota wall on one
 *   account is answered inside the request by switching to the next stored account and sending
 *   again (`AntigravityApi`'s `$failover`, below).
 * - **`registerWebPanel()`** is the web UI's accounts panel (`AccountsPanel`), which used to be
 *   written into the page: the extension describes it, the page draws it in the sidebar's
 *   Extensions group, and `/accounts` opens it.
 * - **The model catalog is discovered** (`Discovery`, pi-antigravity's `refreshModels`): the
 *   deployment's `fetchAvailableModels` grouped into public models, filed in pig's own
 *   `models-store.json` and asked for again after four hours — at session start and after
 *   `/login antigravity` — the extension runs this itself rather than through
 *   `Provider::$refreshModels` and `ModelRefresh` — and on `/antigravity.refresh`, which forces it.
 *
 * The OAuth client is the public Antigravity desktop one unless `ANTIGRAVITY_CLIENT_ID` /
 * `ANTIGRAVITY_CLIENT_SECRET`, or `antigravity.clientId` / `antigravity.clientSecret` in the
 * settings, name another; see `antigravityClient()` below.
 */

use Pig\Agent\AgentToolResult;
use Pig\Ai\Extension\Provider;
use Pig\Ai\AssistantImages;
use Pig\Ai\Http\HttpClient;
use Pig\Ai\ImageContent;
use Pig\Ai\ImagesContext;
use Pig\Ai\ImagesOptions;
use Pig\Ai\ModelType;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\Utils\Oauth\OauthCredentials;
use Pig\Async\AbortSignal;
use Pig\Async\Async;
use Pig\CodingAgent\Auth;
use Pig\CodingAgent\Extensions\ToolDefinition;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Logger;
use Pig\CodingAgent\Usage\UsageReport;
use PigAntigravity\Accounts;
use PigAntigravity\AccountsPanel;
use PigAntigravity\AntigravityApi;
use PigAntigravity\AntigravityOauth;
use PigAntigravity\Catalog;
use PigAntigravity\Credits;
use PigAntigravity\DailyLimitedTransport;
use PigAntigravity\DailyRateLimits;
use PigAntigravity\Discovery;
use PigAntigravity\Enterprise;
use PigAntigravity\GoogleSearch;
use PigAntigravity\ImageGenerator;
use PigAntigravity\LazyAntigravityOauth;
use PigAntigravity\Models;
use PigAntigravity\QuotaClient;
use PigAntigravity\Redaction;
use PigAntigravity\WebFetch\Document;
use PigAntigravity\WebFetch\Markdown;
use PigAntigravity\WebFetch\ReadUrlContent;
use PigAntigravity\WebFetch\SavedPage;
use PigAntigravity\WebFetch\Text;
use PigAntigravity\WebFetch\WebFetch;
use PigAntigravity\WebFetch\WebFetchError;

// The file is named after the extension because pig names an extension by its file: settings
// that say `"disabledExtensions": ["pig-antigravity"]` from the days it was bundled with pig still
// reach it.
//
// A package installed from git is not run through Composer, so nothing autoloads its classes;
// this registers the loader for the package's own namespace, once.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'PigAntigravity\\')) {
        $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, 15)) . '.php';

        if (is_file($file)) {
            require_once $file;
        }
    }
});

return function (ExtensionApi $pig): void {
    $auth = $pig->auth() ?? Auth::discover();
    $accounts = Accounts::beside($auth->path());

    /**
     * pi-antigravity's `syncCurrentAuth()`, run first wherever the accounts are listed or chosen, as
     * upstream's are: `/login antigravity` writes `auth.json` only, and this files that sign-in in
     * the store. `auth.json` is read again for the page's server, which outlives a terminal's sign-in.
     */
    $sync = static function () use ($auth, $accounts): void {
        $auth->reload();
        $accounts->syncCurrentAuth($auth->kind(Models::PROVIDER) === 'oauth' ? $auth->credentials(Models::PROVIDER) : null);
    };

    // Every request to Google is counted against its account's daily limit of 429s by the id it is
    // filed under in the store, so a token renewed every hour does not start the count afresh.
    DailyRateLimits::useAccounts(static fn (string $token): ?string => $accounts->idOfAccess($token));

    $http = new DailyLimitedTransport(new HttpClient());

    /**
     * The OAuth client to sign in and renew under: the environment, then the settings file, then
     * the public desktop client (`AntigravityOauth::client()`).
     *
     * @return array{0: string, 1: string}
     */
    $antigravityClient = static function () use ($auth): array {
        $id = getenv('ANTIGRAVITY_CLIENT_ID');
        $secret = getenv('ANTIGRAVITY_CLIENT_SECRET');
        $setting = static function (string $key) use ($auth): ?string {
            $value = $auth->settings()?->get($key);

            return is_string($value) && $value !== '' ? $value : null;
        };

        return AntigravityOauth::client(
            is_string($id) && $id !== '' ? $id : $setting('antigravity.clientId'),
            is_string($secret) && $secret !== '' ? $secret : $setting('antigravity.clientSecret'),
        );
    };

    // ---- the provider -------------------------------------------------------------------

    /**
     * pi-antigravity's `failoverToNextAccount(triedAccessTokens)`, at a quota wall: the stored
     * accounts in the order they were added (`Accounts::sortedIds()`) whose access token has not
     * been tried, each renewed first when due (`ensureFresh()`) — "Skip accounts whose refresh
     * token is no longer valid" — and the first that is left made the active one in both files;
     * its api key, or null when none is.
     *
     * `$ensureFresh` and `$activate` are made further down, with the OAuth client; the request only
     * comes long after.
     *
     * @param list<string> $tried
     */
    $failover = static function (array $tried) use ($auth, $accounts, $sync, &$ensureFresh, &$activate): ?string {
        $sync();

        foreach ($accounts->sortedIds() as $id) {
            // Nor one that had today's limit of 429s (`DailyRateLimits`), pig's own.
            if (in_array($accounts->accessOf($id), $tried, true) || DailyRateLimits::exceeded($id)) {
                continue;
            }

            try {
                $fresh = $ensureFresh($id);
            } catch (\Throwable) {
                // Upstream's: "Skip accounts whose refresh token is no longer valid."
                continue;
            }

            if ($fresh === null || $accounts->accessOf($fresh) === '' || in_array($accounts->accessOf($fresh), $tried, true)) {
                continue;
            }

            if ($activate($fresh) === null) {
                continue;
            }

            return $auth->apiKey(Models::PROVIDER);
        }

        return null;
    };

    // Resold: `claude-sonnet-5-5` is Anthropic's id, and a bare `--model sonnet` has to keep
    // meaning Anthropic's — see `Models::RESOLD` in the core for the rule this joins.
    /**
     * pi-antigravity's `refreshModels`, as pi's model registry calls it: the stored catalog, the
     * network unless pig is offline, the account's key, and the store to file the answer in. Not
     * with `--no-session`, which reads and writes none of the person's files.
     *
     * @return list<array<string, mixed>> the models now current
     */
    $refreshCatalog = static function (bool $force, ?string $apiKey = null, ?AbortSignal $signal = null, ?string $refreshToken = null) use ($auth): array {
        if ($auth->path() === null) {
            return Discovery::current()['models'];
        }

        return Discovery::refresh(
            Catalog::discover(),
            // pi's `modelNetworkEnabled` is `process.env.PI_OFFLINE === undefined`.
            getenv('PIG_OFFLINE') === false,
            $apiKey ?? $auth->apiKey(Models::PROVIDER),
            $force,
            $signal,
            static fn (array $entry) => Discovery::persist(Catalog::storePath(), $entry),
            // Which account the stored catalog has to be for; the key alone changes every hour.
            refreshToken: $refreshToken ?? $auth->credentials(Models::PROVIDER)?->refresh,
        );
    };

    /** The same, unforced and in the background: what upstream does with `void modelRuntime.refresh()`. */
    $refreshInBackground = static function (?OauthCredentials $signedIn = null) use ($refreshCatalog): void {
        Async::spawn(static function () use ($refreshCatalog, $signedIn): void {
            try {
                $refreshCatalog(false, $signedIn === null ? null : AntigravityOauth::keyFor($signedIn), null, $signedIn?->refresh);
            } catch (Throwable $error) {
                Logger::warning('Antigravity model catalog refresh failed: ' . AntigravityApi::redactSecrets($error->getMessage()));
            }
        });
    };

    // "After you sign in, the provider refreshes its catalog from Antigravity" — with the new
    // account's key, which `auth.json` does not hold yet when the flow returns.
    $oauth = new LazyAntigravityOauth(
        $antigravityClient,
        static fn (OauthCredentials $credentials) => $refreshInBackground($credentials),
    );

    $pig->registerProvider(new Provider(
        id: Models::PROVIDER,
        name: 'Antigravity (Gemini 3, Claude, GPT-OSS)',
        models: Models::fallback(),
        api: new AntigravityApi(failover: $failover),
        oauth: $oauth,
        resold: true,
        images: ImageGenerator::models(),
        imageApi: new ImageGenerator(),
    ));

    // And then the catalog on disk — pig's own store, which `Discovery` keeps, or pi's — which is a
    // newer reading of the same endpoint the fallback was printed from, so it replaces the
    // fallback (`hydrateAntigravityCatalog()`). Not with `--no-session`.
    if ($auth->path() !== null) {
        $catalog = Catalog::discover();
        Discovery::hydrate($catalog);

        foreach ($catalog->problems as $problem) {
            fwrite(STDERR, "antigravity: {$problem}\n");
        }
    }

    // In the background where somebody is at the screen, so startup does not wait for it; waited
    // for in print and RPC mode, which would otherwise be gone before the answer was filed —
    // "so the next headless process hydrates Gemini 4 from the persisted store".
    $pig->on('session_start', static function (mixed $event, ExtensionContext $ctx) use ($refreshInBackground, $refreshCatalog): void {
        if ($ctx->hasUi) {
            $refreshInBackground();

            return;
        }

        try {
            $refreshCatalog(false);
        } catch (Throwable $error) {
            // "Last-known-good catalog stays in place. Forced refreshes still report via the command."
            Logger::warning('Antigravity model catalog refresh failed: ' . AntigravityApi::redactSecrets($error->getMessage()));
        }
    });

    // ---- the second place the credentials live ------------------------------------------

    $auth->useSecondStore(
        Models::PROVIDER,
        static fn (): ?OauthCredentials => $accounts->active(),
        static function (OauthCredentials $previous, OauthCredentials $next) use ($accounts): void {
            $accounts->renewed($previous, $next);
        },
    );

    /**
     * pi-antigravity's `ensureFresh()`: an account about to become the active one has its token
     * renewed first when it is due, so the renewal happens at the switch and not at the next
     * request — and a renewal that fails leaves the switch unmade.
     */
    $ensureFresh = static fn (string $id): ?string => $accounts->ensureFresh(
        $id,
        static fn (OauthCredentials $credentials): OauthCredentials => $oauth->refresh($credentials),
    );

    /** Make one stored account the active one, in both files at once. */
    $activate = static function (string $id) use ($auth, $accounts, $ensureFresh): ?OauthCredentials {
        $id = $ensureFresh($id);

        if ($id === null) {
            return null;
        }

        $accounts->activate($id);
        $active = $accounts->active();

        if ($active !== null) {
            $auth->setCredentials(Models::PROVIDER, $active);
        }

        return $active;
    };

    /** The next account round-robin, in both files. */
    $rotate = static function () use ($accounts, $activate): ?OauthCredentials {
        $next = $accounts->nextId();

        return $next === null ? null : $activate($next);
    };

    /** Forget one; if it was the active one, whichever is left becomes active — or nothing is. */
    $remove = static function (string $id) use ($auth, $accounts, $ensureFresh): bool {
        if (!isset($accounts->accounts()[$id])) {
            return false;
        }

        // Upstream's `removeAccount()`: the account that takes over is made fresh first, and a
        // renewal that fails leaves the removal unmade.
        $successor = $accounts->successorOf($id);

        if ($successor !== null) {
            $ensureFresh($successor);
        }

        $accounts->remove($id);
        $active = $accounts->active();

        if ($active !== null) {
            $auth->setCredentials(Models::PROVIDER, $active);
        } else {
            $auth->remove(Models::PROVIDER);
        }

        return true;
    };

    /** An account by index (1-based) or by email or id. */
    $find = static function (string $target) use ($accounts): ?string {
        $all = $accounts->accounts();

        if (is_numeric($target)) {
            return array_keys($all)[(int) $target - 1] ?? null;
        }

        foreach ($all as $id => $acc) {
            if ($id === $target || ($acc['email'] ?? null) === $target) {
                return (string) $id;
            }
        }

        return null;
    };

    // ---- what every command needs ------------------------------------------------------

    $getAuthAndToken = static function () use ($auth): ?array {
        // `freshCredentials()`, not `credentials()`: the stored access token lives an hour, and
        // reading it raw answered 401 on every command from the second hour on.
        $cred = $auth->freshCredentials(Models::PROVIDER);

        if ($cred === null) {
            return null;
        }

        // pi-antigravity's `getApiKey()`: the credential's project, else the account's default id.
        return [$auth, $cred->access, $cred->projectId ?? AntigravityOauth::defaultProjectId($cred->email ?? 'antigravity-default'), $cred];
    };

    /**
     * The `generate_image` tool's and `/antigravity.image`'s request: `Models::generateImages()` on
     * this provider's image model — the path codemode's `$models->generateImages()` takes — with the
     * active account's key, then the images saved. A registered model, or the id as asked for.
     *
     * @param list<ImageContent> $references images to send beside the prompt
     * @return array{0: AssistantImages, 1: list<string>} the answer and the paths written
     * @throws RuntimeException with the answer's own error when there is no image
     */
    $generateAndSave = static function (string $prompt, string $ratio, string $model, ?string $targetPath, string $cwd, ?AbortSignal $signal, array $references = []) use ($getAuthAndToken): array {
        $authData = $getAuthAndToken();

        if ($authData === null) {
            throw new RuntimeException('No Antigravity credentials. Run /login antigravity first.');
        }

        [, $token, $projectId] = $authData;
        $id = trim($model) !== '' ? trim($model) : ImageGenerator::DEFAULT_MODEL;
        $imageModel = \Pig\Ai\Models::findOfType(ModelType::Image, Models::PROVIDER, $id) ?? ImageGenerator::model($id);
        \assert($imageModel instanceof \Pig\Ai\ImageModel);
        $result = \Pig\Ai\Models::generateImages(
            $imageModel,
            new ImagesContext([new TextContent($prompt), ...$references]),
            new ImagesOptions(
                signal: $signal,
                apiKey: (string) json_encode(['token' => $token, 'projectId' => $projectId]),
                metadata: ['aspectRatio' => $ratio],
            ),
        );

        if ($result->stopReason !== StopReason::Stop) {
            throw new RuntimeException($result->errorMessage ?? 'Image generation failed.');
        }

        return [$result, ImageGenerator::save($result, $targetPath, $cwd)];
    };

    $emit = static function (ExtensionContext $ctx, string $text, string $type = 'info'): void {
        if ($ctx->hasUi) {
            $ctx->ui->notify($text, $type);
        } else {
            echo $text, "\n";
        }
    };

    // ---- the web UI's accounts panel ----------------------------------------------------

    /** The accounts as the panel lists them. */
    $payload = static function () use ($accounts, $sync): array {
        $sync();
        $rows = [];

        foreach ($accounts->accounts() as $id => $entry) {
            $rows[] = [
                'id' => (string) $id,
                'email' => is_string($entry['email'] ?? null) ? $entry['email'] : (string) $id,
                'projectId' => is_string($entry['projectId'] ?? null) ? $entry['projectId'] : null,
                'expires' => is_int($entry['expires'] ?? null) ? $entry['expires'] : null,
                'active' => (string) $id === $accounts->activeId(),
            ];
        }

        return ['accounts' => $rows, 'problems' => $accounts->problems()];
    };

    $pig->registerWebPanel(
        AccountsPanel::ID,
        AccountsPanel::TITLE,
        static function (array $request) use ($payload, $getAuthAndToken): array {
            $locale = $request['locale'];

            if ($request['section'] !== AccountsPanel::USAGE) {
                $state = $payload();

                return AccountsPanel::blocks($state['accounts'], $state['problems'], $locale);
            }

            $authData = $getAuthAndToken();

            if ($authData === null) {
                return [['type' => 'text', 'text' => AccountsPanel::say($locale, 'not_signed_in'), 'tone' => 'muted']];
            }

            [, $token, $projectId] = $authData;

            try {
                return AccountsPanel::usageBlocks((new QuotaClient())->fetchUsage($token, $projectId), $locale);
            } catch (Throwable $e) {
                return [['type' => 'text', 'text' => $e->getMessage(), 'tone' => 'error']];
            }
        },
        static function (string $action, array $args, array $request) use ($activate, $remove, $rotate, $sync): ?string {
            $sync();
            $id = is_string($args['id'] ?? null) ? $args['id'] : '';
            $noSuch = AccountsPanel::say($request['locale'], 'no_such_account', ['id' => $id]);

            try {
                return match ($action) {
                    'activate' => $activate($id) !== null ? null : $noSuch,
                    'remove' => $remove($id) ? null : $noSuch,
                    'rotate' => $rotate() !== null ? null : AccountsPanel::say($request['locale'], 'nothing_to_rotate'),
                    default => "No action '{$action}'.",
                };
            } catch (Throwable $error) {
                // A switch renews the account's token, and that can fail: said, not thrown at the page.
                return AntigravityApi::redactSecrets($error->getMessage());
            }
        },
        icon: '🔑',
        commands: ['accounts', 'antigravity.accounts'],
        // Where the accounts button always was.
        placement: 'header',
        label: AccountsPanel::LABEL,
    );

    // ---- commands -----------------------------------------------------------------------

    $pig->registerCommand(
        'antigravity.usage',
        static function (string $args, ExtensionContext $ctx) use ($getAuthAndToken, $emit): void {
            $authData = $getAuthAndToken();
            if ($authData === null) {
                $emit($ctx, 'No Antigravity credentials. Run /login antigravity first.', 'warning');

                return;
            }

            [, $token, $projectId] = $authData;
            $emit($ctx, 'Fetching Antigravity usage…', 'info');

            try {
                // Coloured in the terminal only: a page or a pipe would show the escape codes.
                $paint = null;

                if ($ctx->hasUi && $ctx->mode() === 'tui') {
                    $theme = $ctx->ui->theme();
                    $paint = static fn (string $role, string $text): string => match ($role) {
                        'heading' => $theme->bold($theme->fg('text', $text)),
                        'note' => $theme->fg('muted', $text),
                        'plenty' => $theme->fg('success', $text),
                        'low' => $theme->fg('warning', $text),
                        'nearlyOut' => $theme->fg('error', $text),
                        default => $theme->fg('dim', $text),
                    };
                }

                $emit($ctx, QuotaClient::formatUsageSummary((new QuotaClient())->fetchUsage($token, $projectId), $paint), 'info');
            } catch (Throwable $e) {
                $emit($ctx, 'Antigravity usage failed: ' . $e->getMessage(), 'error');
            }
        },
        'Show Antigravity shared quota pools (Gemini / Claude+GPT, 5h + weekly)',
    );

    // pig's usage (`registerUsage()`, pig's own): the same pools under `/usage` and in `pig web`'s
    // Usage panel, drawn as every plan is. No footer line: a refresh is three requests to Google
    // (loadCodeAssist, the quota summary, the model catalogue), and every few minutes in the
    // background is more traffic than the developer wants on an Antigravity account.
    $pig->registerUsage(
        'antigravity',
        'Antigravity',
        static function () use ($getAuthAndToken): UsageReport {
            $authData = $getAuthAndToken();

            if ($authData === null) {
                return UsageReport::note('No Antigravity credentials. Run /login antigravity first.');
            }

            [, $token, $projectId] = $authData;

            return QuotaClient::usageReport((new QuotaClient())->fetchUsage($token, $projectId));
        },
    );

    $pig->registerCommand(
        'antigravity.models',
        static function (string $args, ExtensionContext $ctx) use ($getAuthAndToken, $emit): void {
            $authData = $getAuthAndToken();
            if ($authData === null) {
                $emit($ctx, 'No Antigravity credentials. Run /login antigravity first.', 'warning');

                return;
            }

            [, $token, $projectId] = $authData;

            try {
                $usage = (new QuotaClient())->fetchUsage($token, $projectId);
                $emit($ctx, QuotaClient::formatModelsList($usage, preg_match('/\ball\b/i', $args) === 1), 'info');
            } catch (Throwable $e) {
                $emit($ctx, 'Antigravity models failed: ' . $e->getMessage(), 'error');
            }
        },
        'List Antigravity runtime models + remaining pool fraction',
    );

    $pig->registerCommand(
        'antigravity.accounts',
        static function (string $args, ExtensionContext $ctx) use ($accounts, $emit, $activate, $remove, $rotate, $find, $sync): void {
            $sync();
            $trimmed = trim($args);

            if ($trimmed === 'rotate') {
                try {
                    $next = $rotate();
                } catch (Throwable $error) {
                    $emit($ctx, 'Antigravity account not rotated: ' . AntigravityApi::redactSecrets($error->getMessage()), 'error');

                    return;
                }

                $emit($ctx, $next !== null ? 'Rotated Antigravity account to: ' . ($next->email ?? 'next') : 'Only one Antigravity account available; cannot rotate.', $next !== null ? 'info' : 'warning');

                return;
            }

            foreach (['switch ' => $activate, 'remove ' => $remove] as $verb => $action) {
                if (!str_starts_with($trimmed, $verb)) {
                    continue;
                }

                $target = trim(substr($trimmed, strlen($verb)));
                $id = $find($target);

                if ($id === null) {
                    $emit($ctx, "Account '{$target}' not found.", 'error');

                    return;
                }

                try {
                    $action($id);
                } catch (Throwable $error) {
                    $emit($ctx, 'Antigravity account not ' . ($verb === 'switch ' ? 'switched: ' : 'removed: ') . AntigravityApi::redactSecrets($error->getMessage()), 'error');

                    return;
                }

                $emit($ctx, ($verb === 'switch ' ? 'Active Antigravity account: ' : 'Antigravity account removed: ') . $id, 'info');

                return;
            }

            $all = $accounts->accounts();

            if ($all === []) {
                $emit($ctx, 'No linked Antigravity accounts. Run /login antigravity to add one.', 'warning');

                return;
            }

            $active = $accounts->activeId();
            $lines = [];
            $i = 1;

            foreach ($all as $id => $acc) {
                $lines[] = ((string) $id === $active ? '* ' : '  ') . $i++ . '. ' . ($acc['email'] ?? $id);
            }

            $emit($ctx, implode("\n", $lines) . "\n\nUse /antigravity.accounts rotate, /antigravity.accounts switch <index|email> or /antigravity.accounts remove <index|email>.", 'info');
        },
        'List, switch, or remove linked Antigravity Google accounts',
    );

    $pig->registerCommand(
        'antigravity.doctor',
        static function (string $args, ExtensionContext $ctx) use ($getAuthAndToken, $accounts, $emit): void {
            $authData = $getAuthAndToken();
            $tokenStatus = 'none';
            $projectId = 'none';

            if ($authData !== null) {
                [, , $projectId, $cred] = $authData;
                $remSec = (int) (($cred->expires - (int) (microtime(true) * 1000)) / 1000);
                $tokenStatus = $remSec > 0 ? "valid ({$remSec}s remaining)" : 'expired';
            }

            $active = $accounts->active();
            $noExtraTools = (getenv('ANTIGRAVITY_NO_EXTRA_TOOLS') ?: getenv('NOAGY_NO_EXTRA_TOOLS')) === '1';
            $noSearchTool = $noExtraTools || (getenv('ANTIGRAVITY_NO_SEARCH_TOOL') ?: getenv('NOAGY_NO_SEARCH_TOOL')) === '1';
            $noImageTool = $noExtraTools || (getenv('ANTIGRAVITY_NO_IMAGE_TOOL') ?: getenv('NOAGY_NO_IMAGE_TOOL')) === '1';
            $noFetchTool = $noExtraTools || (getenv('ANTIGRAVITY_NO_FETCH_TOOL') ?: getenv('NOAGY_NO_FETCH_TOOL')) === '1';
            $activeTools = array_keys(array_filter(['generate_image' => !$noImageTool, 'google_search' => !$noSearchTool, 'read_url_content' => !$noFetchTool]));

            $emit($ctx, implode("\n", [
                'Antigravity doctor',
                'provider=' . Models::PROVIDER,
                'endpoint=' . QuotaClient::DEFAULT_ENDPOINT,
                'activeAccount=' . ($active?->email ?? ($active !== null ? 'authenticated' : 'none')),
                'linkedAccounts=' . count($accounts->accounts()),
                'projectId=' . $projectId,
                'tokenStatus=' . $tokenStatus,
                'aiCreditOverages=' . (Credits::enabled() ? 'enabled' : 'disabled'),
                'routing=' . Enterprise::describe(),
                ...(WebFetch::lastTrace() !== null ? ['lastFetch=' . WebFetch::lastTrace()] : []),
                'commands=/antigravity.usage /antigravity.models /antigravity.accounts /antigravity.credits /antigravity.doctor /antigravity.refresh /antigravity.image /antigravity.search /antigravity.fetch',
                'tools=' . implode(', ', $activeTools),
            ]), 'info');
        },
        'Show sanitized Antigravity provider diagnostics',
    );

    $pig->registerCommand(
        'antigravity.credits',
        static function (string $args, ExtensionContext $ctx) use ($auth, $getAuthAndToken, $emit): void {
            $mode = strtolower(trim($args));

            try {
                $turnOn = in_array($mode, ['on', 'enable', 'true', '1'], true);

                if ($turnOn || in_array($mode, ['off', 'disable', 'false', '0'], true)) {
                    // The session's own settings where there are some, so its next save keeps the
                    // choice; the person's file read afresh where there are none.
                    $settings = $auth->settings() ?? \Pig\CodingAgent\Settings::load($ctx->cwd);
                    Credits::set($settings, $turnOn);
                    $emit($ctx, $turnOn
                        ? "Antigravity AI credit overages: ENABLED.\nRequests will supply enabledCreditTypes: ['GOOGLE_ONE_AI'] to use credit balance when standard quota is exhausted."
                        : "Antigravity AI credit overages: DISABLED.\nRequests will not tap into AI credits.", 'info');

                    return;
                }

                $lines = [];
                $credits = null;
                $authData = $getAuthAndToken();

                if ($authData !== null) {
                    [, $token, $projectId] = $authData;
                    // `postJsonSafe()` underneath: an account whose balance cannot be read is shown
                    // as reporting none, which is upstream's "best effort".
                    $info = (new QuotaClient())->fetchRemainingCredits($token, $projectId);
                    $credits = $info['availableCredits'];

                    if ($info['planLabel'] !== null) {
                        $lines[] = $info['planLabel'];
                    }
                }

                foreach ($credits ?? [] as $credit) {
                    // `toLocaleString()`: grouped thousands, up to three decimals.
                    $lines[] = 'Remaining AI Credits: ' . rtrim(rtrim(number_format($credit['creditAmount'], 3), '0'), '.') . " ({$credit['creditType']})";
                }

                if ($credits === null) {
                    $lines[] = 'Remaining AI Credits: 0 (or not reported by subscription)';
                }

                $lines[] = 'AI Credit Overages: ' . (Credits::enabled() ? 'ENABLED' : 'DISABLED');
                $lines[] = '';
                $lines[] = 'Usage:';
                $lines[] = '  /antigravity.credits on   - Enable AI credits overage on quota exhaustion';
                $lines[] = '  /antigravity.credits off  - Disable AI credits overage';
                $emit($ctx, implode("\n", $lines), 'info');
            } catch (Throwable $e) {
                $emit($ctx, 'Failed to query or update credit settings: ' . AntigravityApi::redactSecrets($e->getMessage()), 'error');
            }
        },
        'Check remaining AI credits or toggle overages (/antigravity.credits [on|off])',
    );

    $pig->registerCommand(
        'antigravity.refresh',
        static function (string $args, ExtensionContext $ctx) use ($auth, $emit, $refreshCatalog): void {
            $apiKey = $auth->apiKey(Models::PROVIDER);

            if ($apiKey === null) {
                $emit($ctx, 'No Antigravity credentials. Run /login antigravity first.', 'warning');

                return;
            }

            if ($ctx->hasUi) {
                $ctx->ui->notify('Refreshing Antigravity models…', 'info');
            }

            try {
                $refreshCatalog(true, $apiKey);
                $models = Discovery::current()['models'];
                $count = count($models);
                $sample = implode(', ', array_map(
                    static fn (array $model): string => is_string($model['name'] ?? null) && $model['name'] !== '' ? $model['name'] : (string) $model['id'],
                    array_slice($models, 0, 4),
                ));
                $emit($ctx, "Antigravity models refreshed ({$count} available: {$sample}" . ($count > 4 ? ', …' : '') . ')', 'info');
            } catch (Throwable $e) {
                $emit($ctx, 'Antigravity model refresh failed: ' . AntigravityApi::redactSecrets($e->getMessage()), 'error');
            }
        },
        'Force refresh Antigravity dynamic model catalog',
    );

    $pig->registerCommand(
        'antigravity.search',
        static function (string $args, ExtensionContext $ctx) use ($getAuthAndToken, $http, $emit): void {
            $parsed = GoogleSearch::parseSearchArgs($args);
            if ($parsed['query'] === '') {
                $emit($ctx, 'Usage: /antigravity.search [--thinking] [--url <url>] <query>', 'warning');

                return;
            }

            $authData = $getAuthAndToken();
            if ($authData === null) {
                $emit($ctx, 'No Antigravity credentials. Run /login antigravity first.', 'warning');

                return;
            }

            [, $token, $projectId] = $authData;
            $emit($ctx, "Searching Google for \"{$parsed['query']}\"…", 'info');

            try {
                $result = GoogleSearch::executeSearch($http, $token, $projectId, $parsed['query'], null, $parsed['urls'], $parsed['thinking'], null);
                $emit($ctx, $result, 'info');
            } catch (Throwable $e) {
                $emit($ctx, 'Antigravity search failed: ' . $e->getMessage(), 'error');
            }
        },
        'Search the web via Google Search grounding (usage: /antigravity.search [--thinking] [--url <url>] <query>)',
    );

    $pig->registerCommand(
        'antigravity.image',
        static function (string $args, ExtensionContext $ctx) use ($getAuthAndToken, $generateAndSave, $emit): void {
            $usage = 'Usage: /antigravity.image [--ratio 16:9] [--model gemini-3-pro-image] [--path file.png] <prompt>';
            $tokens = preg_split('/\s+/', trim($args), -1, PREG_SPLIT_NO_EMPTY) ?: [];

            if ($tokens === []) {
                $emit($ctx, $usage, 'warning');

                return;
            }

            $ratio = '1:1';
            $model = ImageGenerator::DEFAULT_MODEL;
            $targetPath = null;
            $promptParts = [];

            for ($i = 0; $i < count($tokens); $i++) {
                if (($tokens[$i] === '--ratio' || $tokens[$i] === '--aspect-ratio') && isset($tokens[$i + 1])) {
                    $ratio = $tokens[++$i];
                } elseif ($tokens[$i] === '--model' && isset($tokens[$i + 1])) {
                    $model = $tokens[++$i];
                } elseif ($tokens[$i] === '--path' && isset($tokens[$i + 1])) {
                    $targetPath = $tokens[++$i];
                } else {
                    $promptParts[] = $tokens[$i];
                }
            }

            $prompt = implode(' ', $promptParts);

            if ($prompt === '') {
                $emit($ctx, $usage, 'warning');

                return;
            }

            $authData = $getAuthAndToken();
            if ($authData === null) {
                $emit($ctx, 'No Antigravity credentials. Run /login antigravity first.', 'warning');

                return;
            }

            $emit($ctx, 'Generating Antigravity image…', 'info');

            try {
                [, $savedPaths] = $generateAndSave($prompt, $ratio, $model, $targetPath, $ctx->cwd, null);
                $emit($ctx, 'Saved image to ' . implode(', ', $savedPaths), 'info');
            } catch (Throwable $e) {
                $emit($ctx, 'Antigravity image failed: ' . $e->getMessage(), 'error');
            }
        },
        'Generate an image via Antigravity (usage: /antigravity.image [--ratio 16:9] <prompt>)',
    );

    $pig->registerCommand(
        'antigravity.fetch',
        static function (string $args, ExtensionContext $ctx) use ($getAuthAndToken, $emit): void {
            $parsed = WebFetch::parseFetchCommandArgs($args);

            if ($parsed['url'] === '') {
                $emit($ctx, 'Usage: /antigravity.fetch [--raw] [--path <file>] <url>', 'warning');

                return;
            }

            if (!Document::available()) {
                $emit($ctx, Document::MISSING_EXTENSION, 'warning');

                return;
            }

            try {
                $url = WebFetch::validateFetchTarget($parsed['url']);
                $authData = $getAuthAndToken();

                if ($authData === null) {
                    $emit($ctx, 'No Antigravity credentials. Run /login antigravity first.', 'warning');

                    return;
                }

                [, $token, $projectId] = $authData;

                if ($ctx->hasUi) {
                    $ctx->ui->notify('Reading page via Antigravity…', 'info');
                }

                $result = WebFetch::execute((string) json_encode(['token' => $token, 'projectId' => $projectId]), $url, $parsed['raw']);
                $whole = $result['content'];
                $footer = '';
                $saved = null;

                if ($parsed['path'] !== null) {
                    // The whole page where the person asked for it, and the answer only says so. The
                    // file is written as an image is: inside the working directory, through no link.
                    try {
                        ImageGenerator::writeImage($parsed['path'], $parsed['raw'] ? $whole : WebFetch::formatHeader($result) . $whole, $ctx->cwd);
                    } catch (RuntimeException $error) {
                        throw new RuntimeException(str_replace(['Image path', 'the image'], ['The --path file', 'the page'], $error->getMessage()), previous: $error);
                    }

                    $emit($ctx, WebFetch::formatHeader($result) . "[Whole page saved to: {$parsed['path']} (" . number_format(Text::length($whole)) . ' characters).]', 'info');

                    return;
                }

                if (Text::length(WebFetch::formatHeader($result)) + Text::length($whole) > $result['maxChars']) {
                    // "Raw output is the crawled source itself; converted output keeps its provenance."
                    $saved = $parsed['raw']
                        ? SavedPage::save($whole, Markdown::looksLikeHtml($whole) ? 'html' : 'txt')
                        : SavedPage::save(WebFetch::formatHeader($result) . $whole, 'md');
                    $footer = $saved->note(Text::length($whole), 'Open it to read the rest.');
                }

                try {
                    $emit($ctx, WebFetch::formatResult($result, $footer), 'info');
                } catch (Throwable $error) {
                    // No answer names the file, so none is left behind.
                    $saved?->discard();

                    throw $error;
                }
            } catch (Throwable $caught) {
                // A failed read is this command's answer, in words safe to show.
                $message = $caught instanceof WebFetchError ? $caught->withSavedCopy() : $caught->getMessage();
                $emit($ctx, Redaction::redactSecrets(str_replace(
                    'Do not retry this URL with read_url_content. If permitted, use an available download tool or terminal to download it directly, then read the local file with a PDF reader.',
                    'If you have permission, download the URL directly and open the local file with a PDF reader.',
                    $message,
                )), 'warning');
            }
        },
        'Read a public web page via the Antigravity crawler (usage: /antigravity.fetch [--raw] [--path <file>] <url>)',
    );

    // ---- extra tools: google_search, read_url_content & generate_image -----------------

    $noExtraTools = (getenv('ANTIGRAVITY_NO_EXTRA_TOOLS') ?: getenv('NOAGY_NO_EXTRA_TOOLS')) === '1';
    $noSearchTool = $noExtraTools || (getenv('ANTIGRAVITY_NO_SEARCH_TOOL') ?: getenv('NOAGY_NO_SEARCH_TOOL')) === '1';
    $noImageTool = $noExtraTools || (getenv('ANTIGRAVITY_NO_IMAGE_TOOL') ?: getenv('NOAGY_NO_IMAGE_TOOL')) === '1';
    $noFetchTool = $noExtraTools || (getenv('ANTIGRAVITY_NO_FETCH_TOOL') ?: getenv('NOAGY_NO_FETCH_TOOL')) === '1';

    if (!$noFetchTool) {
        $pig->registerTool(new ToolDefinition(
            name: 'read_url_content',
            label: 'Read URL Content',
            description: "Read a public web page through Google's Antigravity crawler and return it as markdown. Use it for documentation, articles, changelogs, and standards pages when search snippets are not enough. The crawl runs on Google's side: no JavaScript execution, no cookies, and no pages behind a login — for those, ask the user to open the page in their browser.",
            parameters: [
                'type' => 'object',
                'properties' => [
                    'url' => ['type' => 'string', 'description' => 'Public http(s) URL to fetch.'],
                ],
                'required' => ['url'],
            ],
            promptSnippet: 'Read a public web page as markdown via the Antigravity crawler',
            promptGuidelines: [
                'Use read_url_content when you have a specific URL whose contents you need, instead of guessing from a search result summary.',
                'One URL per call, and prefer the page that holds the answer over a site root or a category index.',
                'Long pages return their beginning and save the full page to a local file; read or search that file instead of fetching the URL again.',
                'It cannot log in, run JavaScript, or read local and private addresses, so do not use it for those.',
            ],
            execute: static function (string $id, array $params, ?Closure $onUpdate, ExtensionContext $ctx, ?AbortSignal $signal) use ($getAuthAndToken): AgentToolResult {
                try {
                    if ($signal?->aborted() ?? false) {
                        throw new RuntimeException('Web fetch aborted');
                    }

                    if (!Document::available()) {
                        throw new RuntimeException(Document::MISSING_EXTENSION);
                    }

                    // "Unsafe caller URLs are rejected before credential lookup or progress."
                    $url = WebFetch::validateFetchTarget(is_string($params['url'] ?? null) ? $params['url'] : '');
                    $authData = $getAuthAndToken();

                    if ($authData === null) {
                        throw new RuntimeException('No Antigravity credentials. Run /login antigravity first.');
                    }

                    [, $token, $projectId] = $authData;

                    if ($onUpdate !== null) {
                        $onUpdate(new AgentToolResult([new TextContent('Reading ' . Redaction::redactSecrets($url) . '…')]));
                    }

                    [$text, $details] = ReadUrlContent::run((string) json_encode(['token' => $token, 'projectId' => $projectId]), $url, $signal);

                    return new AgentToolResult([new TextContent($text)], $details);
                } catch (Throwable $caught) {
                    // "Error causes can retain request objects and response text; keep only a
                    // redacted message."
                    throw new RuntimeException(Redaction::redactSecrets($caught instanceof WebFetchError ? $caught->withSavedCopy() : $caught->getMessage()));
                }
            },
        ));
    }

    if (!$noSearchTool) {
        $pig->registerTool(new ToolDefinition(
            name: 'google_search',
            label: 'Google Search',
            description: 'Search the live web using Google Search grounding over Google Cloud Code Assist. Returns an evidence brief, sources, and verified citations.',
            parameters: [
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => 'The search query to look up.'],
                    'instruction' => ['type' => 'string', 'description' => 'Optional specific directive to guide search synthesis.'],
                    'urls' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Optional specific target URLs to analyze in detail.'],
                    'thinking' => ['type' => 'boolean', 'description' => 'Optional flag to enable deep reasoning for search planning.'],
                ],
                'required' => ['query'],
            ],
            execute: static function (string $id, array $params, ?Closure $onUpdate, ExtensionContext $ctx, ?AbortSignal $signal) use ($getAuthAndToken, $http): AgentToolResult {
                if ($onUpdate !== null) {
                    $onUpdate(new AgentToolResult([new TextContent('Searching Google…')]));
                }

                $authData = $getAuthAndToken();
                if ($authData === null) {
                    throw new RuntimeException('No Antigravity credentials. Run /login antigravity first.');
                }

                [, $token, $projectId] = $authData;
                $query = (string) ($params['query'] ?? '');
                $instruction = isset($params['instruction']) && is_string($params['instruction']) ? $params['instruction'] : null;
                $urls = isset($params['urls']) && is_array($params['urls']) ? array_values(array_filter($params['urls'], 'is_string')) : [];
                // Unsaid is not "off": see `GoogleSearch::buildSearchRequest()`.
                $thinking = is_bool($params['thinking'] ?? null) ? $params['thinking'] : null;

                $output = GoogleSearch::executeSearch($http, $token, $projectId, $query, $instruction, $urls, $thinking, $signal);

                return new AgentToolResult([new TextContent($output)]);
            },
        ));
    }

    if (!$noImageTool) {
        $pig->registerTool(new ToolDefinition(
            name: 'generate_image',
            label: 'Generate image',
            description: 'Generate an image via Antigravity using the signed-in Google account, optionally guided by local reference images. Saves under .pig/generated-images/ unless path is set.',
            parameters: [
                'type' => 'object',
                'properties' => [
                    'prompt' => ['type' => 'string', 'description' => 'Image description.'],
                    'aspectRatio' => ['type' => 'string', 'enum' => ImageGenerator::ASPECT_RATIOS, 'description' => 'Aspect ratio for the generated image.'],
                    'model' => ['type' => 'string', 'description' => 'Image model id. Default: ' . ImageGenerator::DEFAULT_MODEL . '.'],
                    'referenceImages' => [
                        'type' => 'array',
                        'items' => ['type' => 'string', 'description' => 'Project-relative reference image path (PNG, JPEG, WebP, or GIF).'],
                        'description' => 'Reference images to send alongside the prompt.',
                    ],
                    'path' => ['type' => 'string', 'description' => 'Project-relative file or directory to save the image.'],
                ],
                'required' => ['prompt'],
            ],
            execute: static function (string $id, array $params, ?Closure $onUpdate, ExtensionContext $ctx, ?AbortSignal $signal) use ($generateAndSave): AgentToolResult {
                $references = ImageGenerator::referenceImages(is_array($params['referenceImages'] ?? null) ? array_values($params['referenceImages']) : [], $ctx->cwd);

                if ($onUpdate !== null) {
                    $onUpdate(new AgentToolResult([new TextContent('Generating image…')]));
                }

                [$result, $savedPaths] = $generateAndSave(
                    (string) ($params['prompt'] ?? ''),
                    (string) ($params['aspectRatio'] ?? '1:1'),
                    (string) ($params['model'] ?? ImageGenerator::DEFAULT_MODEL),
                    isset($params['path']) && is_string($params['path']) ? $params['path'] : null,
                    $ctx->cwd,
                    $signal,
                    $references,
                );

                $notes = trim(implode(' ', array_map(static fn (TextContent $text): string => $text->text, array_values(array_filter($result->output, static fn ($block): bool => $block instanceof TextContent)))));
                $contents = [new TextContent('Saved image to ' . implode(', ', $savedPaths) . ($notes !== '' ? ". {$notes}" : ''))];

                foreach ($result->output as $block) {
                    if ($block instanceof ImageContent) {
                        $contents[] = $block;
                    }
                }

                // The usage goes on the result, where the session bills it like any model call's.
                return new AgentToolResult($contents, ['model' => $result->model, 'savedPaths' => $savedPaths], $result->usage);
            },
        ));
    }
};
