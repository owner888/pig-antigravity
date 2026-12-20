<?php

declare(strict_types=1);

namespace PigAntigravity\Acp;

use Closure;
use Pig\Agent\AgentToolResult;
use Pig\Ai\Extension\Provider as Definition;
use Pig\Ai\ImageContent;
use Pig\Ai\TextContent;
use Pig\Async\AbortSignal;
use Pig\CodingAgent\Extensions\ConfiguredApiKeyAuth;
use Pig\CodingAgent\Extensions\Events\ModelSelectEvent;
use Pig\CodingAgent\Extensions\Events\ThinkingLevelSelectEvent;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\ToolDefinition;
use Pig\CodingAgent\Logger;
use Pig\CodingAgent\Session\CustomEntry;
use Pig\CodingAgent\Usage\UsageView;
use PigAntigravity\Models;
use PigAntigravity\Redaction;
use RuntimeException;
use Throwable;

final class Extension
{
    private const string LEGACY_BINDING = 'antigravity-acp-session';
    private readonly Catalog $catalog;
    private readonly Session $session;
    private readonly Provider $provider;
    private readonly Tasks $tasks;
    private readonly Images $images;
    private readonly PublicReader $reader;

    public function __construct(private readonly ExtensionApi $pig)
    {
        $this->catalog = new Catalog();
        $this->session = new Session($pig->getMcpServers(...), $this->persist(...), $this->catalog);
        $this->provider = new Provider($this->session);
        $this->tasks = new Tasks();
        $this->images = new Images($this->tasks);
        $this->reader = new PublicReader();
    }

    public function register(): void
    {
        $login = new Login();
        $this->pig->registerProvider(new Definition(
            id: Models::PROVIDER,
            name: $login->label(),
            models: $this->catalog->initial(),
            api: $this->provider,
            oauth: $login,
            resold: true,
            apiKeyAuth: new ConfiguredApiKeyAuth(Models::PROVIDER, Cli::MARKER),
            refreshModels: $this->catalog->refresh(...),
            replacesModels: true,
        ));
        $this->pig->registerUsage('antigravity', 'Antigravity', static fn () => Usage::fetch());
        $this->pig->registerSessionDeletionHandler(ConversationDeletion::BINDING, ConversationDeletion::delete(...));

        $this->pig->on('session_start', function ($event, ExtensionContext $ctx): void {
            $this->session->context($ctx);
            $this->session->restore($this->saved($ctx));
            // TUI/RPC already run the host's network refresh; print has no equivalent.
            if (in_array($ctx->mode(), ['print', 'json'], true) && $ctx->model?->provider === Models::PROVIDER && $ctx->isProjectTrusted()) {
                $result = $ctx->modelRegistry->refresh([Models::PROVIDER]);
                if (isset($result->errors[Models::PROVIDER])) {
                    Logger::warning('Antigravity model discovery: ' . Redaction::redactSecrets($result->errors[Models::PROVIDER]->getMessage()));
                }
            }
        });
        $this->pig->on('before_agent_start', fn ($event, ExtensionContext $ctx) => $this->session->context($ctx));
        $this->pig->on('model_select', function (ModelSelectEvent $event, ExtensionContext $ctx): void {
            $this->session->context($ctx);
            if ($event->model->provider === Models::PROVIDER && $ctx->isIdle()) {
                $this->sync($ctx, $event->model, $ctx->thinkingLevel()?->value);
            }
        });
        $this->pig->on('thinking_level_select', function (ThinkingLevelSelectEvent $event, ExtensionContext $ctx): void {
            $this->session->context($ctx);
            if ($ctx->model?->provider === Models::PROVIDER && $ctx->isIdle()) {
                $this->sync($ctx, $ctx->model, $event->level->value);
            }
        });
        foreach (['session_before_switch', 'session_before_fork', 'session_tree', 'session_compact'] as $event) {
            $this->pig->on($event, function ($event, ExtensionContext $ctx): void {
                $this->session->context($ctx);
                $this->session->reset(in_array($event->type(), ['session_tree', 'session_compact'], true));
            });
        }
        $this->pig->on('session_shutdown', function (): void {
            try {
                $this->session->reset();
            } finally {
                $this->tasks->close();
            }
        });
        $this->commands();
        $this->tools();
    }

    private function sync(ExtensionContext $ctx, \Pig\Ai\Model $model, ?string $level): void
    {
        try {
            $this->session->select($model, $level, $ctx->signal);
        } catch (Throwable $error) {
            // As upstream, the next prompt will explicitly synchronize again.
            Logger::warning('Antigravity ACP model selection: ' . Redaction::redactSecrets($error->getMessage()));
        }
    }

    private function saved(ExtensionContext $ctx): ?string
    {
        $store = $ctx->sessionManager;
        if ($store === null || $this->pig->isIncognito()) {
            return null;
        }
        foreach (array_reverse($store->getEntries()) as $entry) {
            $custom = $entry->message;
            if (!$custom instanceof CustomEntry || !in_array($custom->customType, [ConversationDeletion::BINDING, self::LEGACY_BINDING], true)
                || !is_array($custom->data) || ($custom->data['cwd'] ?? null) !== $ctx->cwd) {
                continue;
            }
            if ($custom->customType === ConversationDeletion::BINDING
                && !ConversationDeletion::owns($custom->data, $store->getSessionId(), realpath($store->getSessionFile()) ?: null)) {
                // A fork or imported copy does not own the original ACP conversation.
                return null;
            }
            return is_string($custom->data['sessionId'] ?? null) ? $custom->data['sessionId'] : null;
        }
        return null;
    }

    private function persist(?string $id, ?string $cwd, ?ExtensionContext $ctx): void
    {
        $store = $ctx?->sessionManager;
        if ($store === null || $this->pig->isIncognito()) {
            return;
        }

        $file = $store->getSessionFile();
        $data = ['sessionId' => $id, 'cwd' => $cwd];
        $type = self::LEGACY_BINDING;
        // A SQL session can resume ACP but must never authorize cleanup using the server's CLI.
        if (str_ends_with($file, '.jsonl')) {
            $type = ConversationDeletion::BINDING;
            $data['pigSessionId'] = $store->getSessionId();
            $data['pigSessionFile'] = $file;
        }

        $this->pig->appendEntry($type, $data, persist: true, expectedSessionId: $store->getSessionId());
    }

    private function commands(): void
    {
        $this->command('acp', 'Inspect or configure Antigravity ACP', $this->acp(...));
        $this->command('usage', 'Show official agy quota pools and the current ACP context',
            fn (string $args, ExtensionContext $ctx): string => UsageView::text(Usage::fetch($ctx->signal), title: 'Antigravity Usage (via agy CLI)')
                . "\n\n" . $this->session->contextUsageLine());
        $this->command('models', 'List models and thinking levels via official agy models', function (string $args, ExtensionContext $ctx): string {
            $models = $this->session->snapshot()['models'];
            $models = $models === [] ? $this->catalog->discover($ctx->signal, $ctx->cwd) : $models;
            $grouped = Catalog::group($models)['models'];
            $lines = ['Antigravity Models via agy ACP (' . count($grouped) . ' grouped / ' . count($models) . ' runtime variants):'];
            foreach ($grouped as $model) {
                $levels = array_keys(array_filter($model['thinkingLevelMap'] ?? [], static fn (?string $name): bool => $name !== null));
                $lines[] = "  antigravity/{$model['id']} — {$model['name']}" . ($levels === [] ? '' : ' [' . implode(', ', $levels) . ']');
            }
            return implode("\n", $lines);
        });
        $this->command('credits', 'Inspect or toggle useG1Credits in official agy settings', static function (string $args, ExtensionContext $ctx): string {
            $mode = strtolower(trim($args));
            if (in_array($mode, ['on', 'enable', 'true', '1', 'off', 'disable', 'false', '0'], true)) {
                if (!$ctx->isIdle()) {
                    throw new RuntimeException('Wait for the current turn before changing credit spending.');
                }
                Credits::set(in_array($mode, ['on', 'enable', 'true', '1'], true));
            }
            return 'AI Credit Overages (agy settings): ' . (Credits::enabled() ? 'ENABLED' : 'DISABLED') . "\nSettings file: " . Credits::path()
                . "\nUsage: /antigravity.credits on|off";
        });
        $this->command('refresh', 'Force-refresh the catalogue via official agy models', static function (string $args, ExtensionContext $ctx): string {
            $result = $ctx->modelRegistry->refresh([Models::PROVIDER], $ctx->signal, force: true);
            if (isset($result->errors[Models::PROVIDER])) {
                throw $result->errors[Models::PROVIDER];
            }
            $models = $ctx->modelRegistry->getProvider(Models::PROVIDER)?->models ?? [];
            return 'Antigravity models refreshed (' . count($models) . ' available).';
        });
        $this->command('search', 'Search via agy ACP: [--thinking] [--url <url>] <query>', function (string $args, ExtensionContext $ctx): string {
            [$query, $flags] = self::arguments($args, ['--thinking' => 'thinking', '-t' => 'thinking'], ['--url' => 'url', '-u' => 'url']);
            return $this->tasks->search($query, $ctx->cwd, $flags['url'] ?? [], $flags['thinking'] ?? false, signal: $ctx->signal);
        });
        $this->command('image', 'Generate an image via agy ACP: [--ratio X:Y] [--path file] <prompt>', function (string $args, ExtensionContext $ctx): string {
            [$prompt, $flags] = self::arguments($args, [], [
                '--ratio' => 'ratio', '--aspect-ratio' => 'ratio', '-r' => 'ratio', '--path' => 'path', '-o' => 'path',
                '--model' => 'model', '-m' => 'model',
            ]);
            $result = $this->images->generate($prompt, $ctx->cwd, $flags['ratio'][0] ?? null, $flags['path'][0] ?? null, signal: $ctx->signal);
            return 'Saved image to ' . $result['savedPath'];
        });
        $this->command('fetch', 'Read a public page as Markdown: [--raw] <url>', function (string $args, ExtensionContext $ctx): string {
            [$url, $flags] = self::arguments($args, ['--raw' => 'raw'], []);
            return $this->reader->read($url, $flags['raw'] ?? false, $ctx->signal)['content'];
        });
        $this->command('doctor', 'Show sanitized Antigravity ACP diagnostics', fn (): string => $this->status(doctor: true));
    }

    private function acp(string $args, ExtensionContext $ctx): string
    {
        $this->session->context($ctx);
        [$command, $value] = array_pad(preg_split('/\s+/', trim($args), 2) ?: [], 2, '');
        $command = strtolower($command);
        if (in_array($command, ['mode', 'auto-approve', 'login', 'reset', 'commands', 'run'], true) && !$ctx->isIdle()) {
            throw new RuntimeException('Wait for the current Antigravity turn to finish.');
        }
        switch ($command) {
            case 'mode':
                if (!in_array(strtolower($value), Cli::MODES, true)) {
                    return 'Usage: /antigravity.acp mode <' . implode('|', Cli::MODES) . '>';
                }
                $this->session->setMode(strtolower($value), $ctx->signal);
                return 'Antigravity ACP mode: ' . strtolower($value);
            case 'auto-approve':
                if (!in_array(strtolower($value), ['on', 'off'], true)) {
                    return 'Usage: /antigravity.acp auto-approve <on|off>';
                }
                $this->session->setAutoApprove(strtolower($value) === 'on');
                return 'Antigravity ACP auto-approve: ' . strtolower($value);
            case 'reset':
                $this->session->reset(forgetSaved: true);
                return 'Antigravity ACP session reset. The next prompt starts a fresh session.';
            case 'login':
                $ctx->ui->notify('Launching official `agy acp --login`…');
                $this->session->reset(forgetSaved: true);
                Cli::run(['acp', '--login'], $ctx->signal, 300.0);
                return 'Antigravity CLI (`agy`) login completed.';
            case 'commands':
                $this->session->ensure(signal: $ctx->signal);
                $lines = [];
                foreach ($this->session->snapshot()['commands'] as $item) {
                    if (is_string($item['name'] ?? null)) {
                        $lines[] = '  /' . $item['name'] . (isset($item['description']) ? ' — ' . strtok($item['description'], "\n") : '');
                    }
                }
                return $lines === [] ? 'No slash commands reported by Antigravity ACP yet.' : "Antigravity ACP commands & skills:\n"
                    . implode("\n", $lines) . "\nRun one with /antigravity.acp run /<command> [args]";
            case 'run':
                if ($value === '' || $ctx->model?->provider !== Models::PROVIDER) {
                    return 'Select an Antigravity model, then use /antigravity.acp run /<command> [args].';
                }
                $this->pig->sendUserMessage('/' . ltrim($value, '/'), ['expandPromptTemplates' => false]);
                return '';
            default:
                return $this->status() . "\n\nUsage: /antigravity.acp status|mode|auto-approve|commands|run|reset|login";
        }
    }

    private function status(bool $doctor = false): string
    {
        $snap = $this->session->snapshot();
        $lines = [
            $doctor ? 'Antigravity doctor' : 'Antigravity ACP',
            'provider=antigravity', 'transport=' . Cli::TRANSPORT,
            'serverAlive=' . ($snap['alive'] ? 'true' : 'false'),
            'agentVersion=' . ($snap['agentVersion'] ?? '-'),
            'tier=' . ($snap['tier'] ?? '-'),
            'sessionId=' . ($snap['sessionId'] ?? '-'),
            'mode=' . $snap['mode'],
            'autoApprove=' . ($snap['autoApprove'] ? 'enabled' : 'disabled'),
            'toolsBridged=' . $snap['toolsBridged'],
            'activeModel=' . ($snap['model'] ?? '-') . ($snap['thoughtLevel'] === null ? '' : " ({$snap['thoughtLevel']})"),
            $this->session->contextUsageLine(),
        ];
        if ($doctor) {
            try {
                $lines[] = 'runtimeCli=' . basename(Cli::binary());
                $lines[] = 'aiCreditOverages=' . (Credits::enabled() ? 'enabled' : 'disabled');
            } catch (Throwable $error) {
                $lines[] = 'runtimeError=' . Redaction::redactSecrets($error->getMessage());
            }
            foreach ($this->provider->diagnostics() as $name => $value) {
                $lines[] = 'last.' . $name . '=' . ($value === null ? '-' : $value);
            }
        }
        return implode("\n", $lines);
    }

    private function command(string $name, string $description, Closure $handler): void
    {
        $this->pig->registerCommand('antigravity.' . $name, [
            'description' => $description,
            'handler' => static function (string $args, ExtensionContext $ctx) use ($handler): void {
                try {
                    $output = $handler($args, $ctx);
                    $level = 'info';
                } catch (Throwable $error) {
                    $output = Redaction::redactSecrets($error->getMessage());
                    $level = 'error';
                }
                if ($output !== '') {
                    if ($ctx->hasUi) {
                        $ctx->ui->notify($output, $level);
                    } else {
                        echo $output, "\n";
                    }
                }
            },
        ]);
    }

    private function tools(): void
    {
        if (Cli::enabled('NO_EXTRA_TOOLS')) {
            return;
        }
        $exposure = Cli::enabled('DEFER_TOOLS') ? 'deferred' : 'direct';
        $string = ['type' => 'string'];
        $strings = ['type' => 'array', 'items' => $string];
        if (!Cli::enabled('NO_SEARCH_TOOL')) {
            $this->pig->registerTool(new ToolDefinition(
                'google_search', 'Google Search', 'Search the web via official Antigravity ACP and return an evidence brief with citations.',
                ['type' => 'object', 'required' => ['query'], 'properties' => [
                    'query' => $string, 'instruction' => $string, 'urls' => $strings, 'thinking' => ['type' => 'boolean'],
                ]],
                function (string $id, array $params, ?AbortSignal $signal, ?Closure $onUpdate, ExtensionContext $ctx): AgentToolResult {
                    $status = static fn (string $message) => $onUpdate?->__invoke(new AgentToolResult([new TextContent($message)]));
                    $status('Searching via Antigravity ACP…');
                    $text = $this->tasks->search(
                        $params['query'], $ctx->cwd, $params['urls'] ?? [], $params['thinking'] ?? false,
                        $params['instruction'] ?? null, $signal, $status,
                    );
                    return new AgentToolResult([new TextContent($text)]);
                },
                exposure: $exposure, annotations: ['readOnlyHint' => true, 'openWorldHint' => true],
            ));
        }
        if (!Cli::enabled('NO_IMAGE_TOOL')) {
            $this->pig->registerTool(new ToolDefinition(
                'generate_image', 'Generate image', 'Generate an image through agy ACP with optional project-relative reference images.',
                ['type' => 'object', 'required' => ['prompt'], 'properties' => [
                    'prompt' => $string, 'path' => $string, 'aspectRatio' => ['type' => 'string', 'enum' => Images::RATIOS], 'referenceImages' => $strings,
                ]],
                function (string $id, array $params, ?AbortSignal $signal, ?Closure $onUpdate, ExtensionContext $ctx): AgentToolResult {
                    $status = static fn (string $message) => $onUpdate?->__invoke(new AgentToolResult([new TextContent($message)]));
                    $status('Generating image via Antigravity ACP…');
                    $image = $this->images->generate(
                        $params['prompt'], $ctx->cwd, $params['aspectRatio'] ?? null, $params['path'] ?? null,
                        $params['referenceImages'] ?? [], $signal, $status,
                    );
                    return new AgentToolResult([
                        new TextContent('Saved generated image to ' . $image['savedPath']),
                        new ImageContent($image['data'], $image['mimeType']),
                    ], ['savedPath' => $image['savedPath'], 'mimeType' => $image['mimeType']]);
                },
                exposure: $exposure,
            ));
        }
        if (!Cli::enabled('NO_FETCH_TOOL')) {
            $this->pig->registerTool(new ToolDefinition(
                'read_url_content', 'Read URL Content', 'Read a public HTTP(S) page as Markdown, without running JavaScript; private and local addresses are blocked.',
                ['type' => 'object', 'required' => ['url'], 'properties' => ['url' => $string]],
                function (string $id, array $params, ?AbortSignal $signal, ?Closure $onUpdate): AgentToolResult {
                    $onUpdate?->__invoke(new AgentToolResult([new TextContent('Reading ' . Redaction::redactSecrets($params['url']) . '…')]));
                    $result = $this->reader->read($params['url'], signal: $signal);
                    $text = $result['content'];
                    unset($result['content']);
                    return new AgentToolResult([new TextContent($text)], $result);
                },
                exposure: $exposure, annotations: ['readOnlyHint' => true, 'openWorldHint' => true],
            ));
        }
    }

    private static function arguments(string $raw, array $booleans, array $values): array
    {
        preg_match_all('/"[^"]*"|\'[^\']*\'|\S+/', trim($raw), $match);
        $tokens = $match[0];
        $parts = $flags = [];
        for ($i = 0; $i < count($tokens); $i++) {
            $token = $tokens[$i];
            if (isset($booleans[$token])) {
                $flags[$booleans[$token]] = true;
            } elseif (isset($values[$token])) {
                if (!isset($tokens[++$i])) {
                    throw new RuntimeException("{$token} requires a value.");
                }
                $flags[$values[$token]][] = trim($tokens[$i], "\"'");
            } else {
                $parts[] = trim($token, "\"'");
            }
        }
        return [implode(' ', $parts), $flags];
    }
}
