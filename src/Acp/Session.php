<?php

declare(strict_types=1);

namespace PigAntigravity\Acp;

use Closure;
use Pig\Ai\Model;
use Pig\Ai\Tool;
use Pig\Async\AbortSignal;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Logger;
use Pig\CodingAgent\RegisteredMcpServer;
use PigAntigravity\Redaction;
use RuntimeException;
use Throwable;

/** Owns one official ACP agent session and the bridge exported to that session. */
final class Session
{
    private ?Client $client = null;
    private ?string $id = null;
    private ?string $cwd = null;
    private ?string $signature = null;
    private ?string $resumeId = null;
    private ?string $runtimeModel = null;
    private ?string $thought = null;
    private ?string $version = null;
    private ?string $tier = null;
    /** @var array{id: string, used: int, size: int}|null */
    private ?array $contextUsage = null;
    private ?Turn $turn = null;
    private ?ExtensionContext $context = null;
    private array $config = [];
    private array $models = [];
    private array $commands = [];
    private int $syncedTurns = 0;
    private int $toolCount = 0;
    private string $mode;
    private bool $autoApprove;
    private readonly Bridge $bridge;

    /** @param Closure(): list<RegisteredMcpServer> $mcpServers */
    public function __construct(
        private readonly Closure $mcpServers,
        private readonly Closure $persist,
        private readonly Catalog $catalog,
    ) {
        $mode = Cli::env('ACP_MODE');
        $this->mode = in_array($mode, Cli::MODES, true) ? $mode : 'default';
        $this->autoApprove = Cli::enabled('ACP_AUTO_APPROVE') || Cli::enabled('ACP_DANGEROUSLY_SKIP_PERMISSIONS');
        $this->bridge = new Bridge(fn (string $name, array $arguments): array => (
            $this->turn ?? throw new RuntimeException('No active Antigravity ACP prompt')
        )->tool($name, $arguments));
    }

    public function context(ExtensionContext $context): void
    {
        $this->context = $context;
    }

    public function assertOwner(?string $hostSessionId): void
    {
        $bound = $this->context?->sessionManager?->getSessionId();
        if ($bound !== null && $hostSessionId !== $bound) {
            throw new RuntimeException('Antigravity ACP cannot share an agent session across pig conversations.');
        }
    }

    public function restore(?string $id): void
    {
        $this->resumeId = $id;
    }

    /** Cumulative context from ACP, independent of the CLI's subscription quota or a turn's tokens. */
    public function contextUsageLine(): string
    {
        $usage = $this->contextUsage;
        if ($usage === null || $usage['id'] !== $this->id) {
            return 'ACP context: not reported';
        }

        return sprintf(
            'ACP context: %s / %s tokens (%s%%)',
            number_format($usage['used']),
            number_format($usage['size']),
            number_format($usage['used'] / $usage['size'] * 100, 1),
        );
    }

    public function snapshot(): array
    {
        return [
            'alive' => $this->client?->alive() === true,
            'sessionId' => $this->id ?? $this->resumeId,
            'mode' => $this->mode,
            'autoApprove' => $this->autoApprove,
            'model' => $this->runtimeModel,
            'thoughtLevel' => $this->thought,
            'models' => $this->models,
            'commands' => $this->commands,
            'agentVersion' => $this->version,
            'tier' => $this->tier,
            'toolsBridged' => $this->toolCount,
        ];
    }

    public function turn(): ?Turn
    {
        return $this->turn;
    }

    public function begin(array $blocks, int $count, ?AbortSignal $signal): Turn
    {
        $renderer = null;
        try {
            $renderer = $this->context?->toolExecutionRenderer(persist: true);
        } catch (Throwable $error) {
            Logger::warning('Antigravity tool renderer: ' . Redaction::redactSecrets($error->getMessage()));
        }
        $turn = $this->turn = new Turn(
            $this->client ?? throw new RuntimeException('Antigravity ACP is not running'),
            $this->id ?? throw new RuntimeException('No Antigravity ACP session'),
            $count,
            $signal,
            $renderer === null ? null : new NativeToolCards($renderer),
        );
        $this->context?->ui->setWorkingMessage('Antigravity ACP');
        $turn->start($blocks);

        return $turn;
    }

    public function end(Turn $turn, bool $synced): void
    {
        if ($this->turn === $turn) {
            $this->turn = null;
            if ($synced) {
                $this->syncedTurns = $turn->userTurns;
            }
            $this->context?->ui->setWorkingMessage();
        }
    }

    /**
     * Runs a stateless one-off request (compaction, branch summary, translation, bug report)
     * in an isolated, restricted, tool-less ACP session without touching the conversation's session.
     *
     * @param list<array<string, mixed>> $blocks
     * @return array{turn: Turn, close: Closure(): void, model: string}
     */
    public function beginOneOff(
        Model $model,
        ?string $thinking,
        ?string $systemPrompt,
        array $blocks,
        ?AbortSignal $signal,
    ): array {
        $signal?->throwIfAborted();
        $cwd = $this->context?->cwd ?? getcwd();
        if ($cwd === false) {
            throw new RuntimeException('Could not determine the Antigravity workspace');
        }

        $turn = null;
        $sessionId = null;
        $client = new Client(
            Cli::transport($cwd, restricted: true),
            static function (array $notification) use (&$turn, &$sessionId): void {
                $id = $notification['sessionId'] ?? null;
                if (!is_string($id) || $sessionId === null || $id !== $sessionId) {
                    return;
                }
                $update = $notification['update'] ?? null;
                if (!is_array($update) || $turn === null) {
                    return;
                }
                $kind = $update['sessionUpdate'] ?? null;
                if (($kind === 'agent_message_chunk' || $kind === 'agent_thought_chunk')
                    && is_string($text = $update['content']['text'] ?? null)) {
                    $clean = self::clean($text);
                    if ($clean !== '') {
                        $turn->chunk($kind === 'agent_message_chunk' ? 'text' : 'thinking', $clean);
                    }
                }
            },
            // Never approve tool calls or permissions in a stateless summarization helper.
            static fn (array $params): ?string => null,
        );
        $close = static function () use ($client, &$sessionId): void {
            $id = $sessionId;
            $sessionId = null;
            try {
                if ($id !== null && $client->alive()) {
                    $client->request('session/close', ['sessionId' => $id], timeout: 3.0);
                }
            } catch (Throwable) {
                // Closing the subprocess ends the ephemeral session cleanly even if session/close is unsupported.
            } finally {
                $client->close();
            }
        };

        try {
            $client->initialize($signal);
            $params = ['cwd' => $cwd, 'mcpServers' => []];
            if ($systemPrompt !== null && trim($systemPrompt) !== '') {
                $params['_meta']['antigravity']['systemPrompt']['append'] = trim($systemPrompt);
            }
            $reply = $client->request('session/new', $params, $signal);
            $id = $reply['sessionId'] ?? null;
            if (!is_string($id) || $id === '') {
                throw new RuntimeException('Antigravity ACP returned no session ID');
            }
            $sessionId = $id;
            $selected = $this->selectOneOff(
                $client,
                $id,
                $reply['configOptions'] ?? [],
                $reply['models']['availableModels'] ?? [],
                $reply['models']['currentModelId'] ?? null,
                $model,
                $thinking,
                $signal,
            );
            $turn = new Turn($client, $id, 1, $signal, null);
            $turn->start($blocks);

            return ['turn' => $turn, 'close' => $close, 'model' => $selected];
        } catch (Throwable $error) {
            $close();
            throw $error;
        }
    }

    public function syncedTurns(): int
    {
        return $this->syncedTurns;
    }

    /** @param list<Tool> $tools true when a fresh agent needs prior context */
    public function ensure(array $tools = [], ?AbortSignal $signal = null): bool
    {
        $signal?->throwIfAborted();
        $cwd = $this->context?->cwd ?? getcwd();
        if ($cwd === false) {
            throw new RuntimeException('Could not determine the Antigravity workspace');
        }
        $tools = array_values(array_filter($tools, static fn (Tool $tool): bool => !in_array($tool->name, ['google_search', 'generate_image'], true)));
        $names = array_map(static fn (Tool $tool): string => $tool->name, $tools);
        $sorted = $names;
        sort($sorted);
        $signature = implode(',', $sorted);
        if ($this->client?->alive() && $this->id !== null && $cwd === $this->cwd && ($signature === $this->signature || $tools === [])) {
            $this->bridge->setTools($tools);
            $this->toolCount = count($tools);
            return false;
        }
        if ($this->id !== null && $this->client?->alive()) {
            $this->reset();
        }
        if ($this->client?->alive() !== true) {
            $this->bridge->close();
            $this->id = null;
            $this->contextUsage = null;
            $this->client?->close();
            $client = new Client(Cli::transport($cwd, $this->autoApprove), $this->update(...), $this->permission(...));
            try {
                $init = $client->initialize($signal);
            } catch (Throwable $error) {
                $client->close();
                throw $error;
            }
            $this->client = $client;
            $this->version = $init['agentInfo']['version'] ?? null;
        }

        $servers = self::servers(($this->mcpServers)());
        if ($tools !== []) {
            $this->bridge->setTools($tools);
            array_unshift($servers, $this->bridge->descriptor());
        }
        $params = ['cwd' => $cwd, 'mcpServers' => $servers];
        $resume = $this->resumeId;
        if ($resume !== null) {
            try {
                $reply = $this->client->request('session/load', ['sessionId' => $resume, ...$params], $signal);
                if (($reply['sessionId'] ?? $resume) !== $resume) {
                    throw new RuntimeException('Antigravity ACP loaded a different conversation');
                }
            } catch (Throwable $error) {
                try {
                    $this->reset();
                } finally {
                    $this->restore($resume);
                }
                $signal?->throwIfAborted();
                if (Cli::accountRefused($error)) {
                    throw $error;
                }
                // Unlike upstream, never turn a failed resume into a new conversation.
                throw new RuntimeException(
                    'Could not resume Antigravity ACP: ' . Redaction::redactSecrets($error->getMessage())
                    . '. The saved session was kept. Retry or use /antigravity.acp reset to start fresh.',
                    previous: $error,
                );
            }
        }
        if ($resume === null) {
            if ($tools !== []) {
                $params['_meta']['antigravity']['systemPrompt']['append'] =
                    'You are running inside pig. Its native tools are on MCP server "pig": ' . implode(', ', $names) . ".\n"
                    . 'Prefer these tools through call_mcp_tool with ServerName "pig" over overlapping built-in file and shell tools. '
                    . 'For web search and image generation use the native search_web tool and image-generator subagent.';
            }
            $reply = $this->client->request('session/new', $params, $signal);
        }

        $id = $reply['sessionId'] ?? $resume;
        if (!is_string($id) || $id === '') {
            throw new RuntimeException('Antigravity ACP returned no session ID');
        }
        $this->id = $this->resumeId = $id;
        $this->cwd = $cwd;
        $this->signature = $signature;
        $this->toolCount = count($tools);
        $this->models = $reply['models']['availableModels'] ?? [];
        $this->runtimeModel = $reply['models']['currentModelId'] ?? null;
        $this->tier = $reply['_meta']['antigravity']['tier']['name'] ?? null;
        $requested = $resume !== null ? ($reply['modes']['currentModeId'] ?? $this->mode) : $this->mode;
        $this->ingest($reply['configOptions'] ?? []);
        if (in_array($requested, Cli::MODES, true)) {
            $this->setMode($requested, $signal);
        }
        if ($resume === null) {
            ($this->persist)($id, $cwd, $this->context);
        }
        $this->badge();

        return $resume === null;
    }

    public function select(Model $model, ?string $thinking, ?AbortSignal $signal = null): string
    {
        if ($this->id === null || $this->client?->alive() !== true) {
            return $model->id;
        }
        $thinking ??= $this->context?->thinkingLevel()?->value;
        $modelOption = $this->option('model');
        $base = preg_replace('/-(?:extra-low|extra-high|xhigh|thinking|minimal|medium|high|low)$/', '', $model->id);
        if ($modelOption !== null && ($choices = self::values($modelOption)) !== []) {
            $target = in_array($model->id, $choices, true) ? $model->id : $base;
            if (in_array($target, $choices, true) && $target !== $this->runtimeModel) {
                $this->setOption($modelOption['id'], $target, $signal);
                $this->runtimeModel = $target;
            }
            $thought = $this->option('thought_level');
            $values = self::values($thought ?? []);
            $fallback = match ($thinking) {
                'off' => ['low', 'minimal', 'medium'],
                'minimal', 'low' => ['low', 'medium'],
                'medium' => ['medium', 'low', 'high'],
                'high' => ['high', 'medium', 'xhigh'],
                'xhigh', 'max' => ['xhigh', 'high', 'medium'],
                default => [],
            };
            foreach (array_filter([$thinking, ...$fallback]) as $value) {
                if (in_array($value, $values, true)) {
                    if ($value !== $this->thought) {
                        $this->setOption($thought['id'], $value, $signal);
                        $this->thought = $value;
                    }
                    break;
                }
            }
        } else {
            $target = $this->catalog->runtimeId($model->id, $thinking);
            $ids = array_column($this->models, 'modelId');
            if ($ids !== [] && !in_array($target, $ids, true)) {
                foreach ($ids as $id) {
                    if ($id === $model->id || str_starts_with($id, $base . '-')) {
                        $target = $id;
                        break;
                    }
                }
            }
            if ($target !== $this->runtimeModel) {
                $this->client->request('session/set_model', ['sessionId' => $this->id, 'modelId' => $target], $signal);
                $this->runtimeModel = $target;
            }
        }

        $modelId = $this->runtimeModel ?? $model->id;
        return $this->thought === null ? $modelId : "{$modelId} ({$this->thought})";
    }

    private function selectOneOff(
        Client $client,
        string $sessionId,
        array $config,
        array $models,
        ?string $runtimeModel,
        Model $model,
        ?string $thinking,
        ?AbortSignal $signal,
    ): string {
        $option = static function (array $list, string $id): ?array {
            foreach ($list as $item) {
                if (($item['id'] ?? null) === $id || ($item['category'] ?? null) === $id) {
                    return $item;
                }
            }
            return null;
        };
        $thought = $option($config, 'thought_level')['currentValue'] ?? null;
        $runtimeModel = $option($config, 'model')['currentValue'] ?? $runtimeModel;
        $base = preg_replace('/-(?:extra-low|extra-high|xhigh|thinking|minimal|medium|high|low)$/', '', $model->id);
        $modelOption = $option($config, 'model');
        if ($modelOption !== null && ($choices = self::values($modelOption)) !== []) {
            $target = in_array($model->id, $choices, true) ? $model->id : $base;
            if (in_array($target, $choices, true) && $target !== $runtimeModel) {
                $reply = $client->request('session/set_config_option', [
                    'sessionId' => $sessionId, 'configId' => $modelOption['id'], 'value' => $target,
                ], $signal);
                if (!empty($reply['configOptions'])) {
                    $config = $reply['configOptions'];
                }
                $runtimeModel = $option($config, 'model')['currentValue'] ?? $target;
            }
            $thoughtOption = $option($config, 'thought_level');
            $values = self::values($thoughtOption ?? []);
            $fallback = match ($thinking) {
                'off' => ['low', 'minimal', 'medium'],
                'minimal', 'low' => ['low', 'medium'],
                'medium' => ['medium', 'low', 'high'],
                'high' => ['high', 'medium', 'xhigh'],
                'xhigh', 'max' => ['xhigh', 'high', 'medium'],
                default => [],
            };
            foreach (array_filter([$thinking, ...$fallback]) as $value) {
                if (in_array($value, $values, true)) {
                    if ($value !== $thought) {
                        $reply = $client->request('session/set_config_option', [
                            'sessionId' => $sessionId, 'configId' => $thoughtOption['id'], 'value' => $value,
                        ], $signal);
                        if (!empty($reply['configOptions'])) {
                            $config = $reply['configOptions'];
                        }
                        $thought = $option($config, 'thought_level')['currentValue'] ?? $value;
                    }
                    break;
                }
            }
        } else {
            $target = $this->catalog->runtimeId($model->id, $thinking);
            $ids = array_column($models, 'modelId');
            if ($ids !== [] && !in_array($target, $ids, true)) {
                foreach ($ids as $id) {
                    if ($id === $model->id || str_starts_with($id, $base . '-')) {
                        $target = $id;
                        break;
                    }
                }
            }
            if ($target !== $runtimeModel) {
                $client->request('session/set_model', ['sessionId' => $sessionId, 'modelId' => $target], $signal);
                $runtimeModel = $target;
            }
        }

        $modelId = $runtimeModel ?? $model->id;
        return $thought === null ? $modelId : "{$modelId} ({$thought})";
    }

    public function setMode(string $mode, ?AbortSignal $signal = null): void
    {
        if (!in_array($mode, Cli::MODES, true)) {
            throw new RuntimeException('Unknown Antigravity ACP mode');
        }
        if ($this->id !== null && $this->client?->alive()) {
            $option = $this->option('mode');
            if ($option !== null && ($option['currentValue'] ?? null) !== $mode) {
                $this->setOption($option['id'], $mode, $signal);
            } elseif ($option === null && ($mode !== 'default' || $this->mode !== 'default')) {
                $this->client->request('session/set_mode', ['sessionId' => $this->id, 'modeId' => $mode], $signal);
            }
        }
        $this->mode = $mode;
        $this->badge();
    }

    public function setAutoApprove(bool $value): void
    {
        if ($this->autoApprove && !$value && $this->client !== null) {
            // A child started with --dangerously-skip-permissions cannot revoke that flag in place.
            $saved = $this->id ?? $this->resumeId;
            $this->reset();
            $this->restore($saved);
        }
        $this->autoApprove = $value;
        $this->badge();
    }

    public function reset(bool $forgetSaved = false): void
    {
        $id = $this->id;
        $this->id = $this->resumeId = null;
        $this->syncedTurns = $this->toolCount = 0;
        $this->runtimeModel = $this->thought = $this->tier = null;
        $this->contextUsage = null;
        $this->config = $this->models = $this->commands = [];
        try {
            $this->turn?->cancel('Antigravity ACP session reset');
            if ($id !== null && $this->client?->alive()) {
                try {
                    $this->client->request('session/close', ['sessionId' => $id], timeout: 3.0);
                } catch (Throwable $error) {
                    // The close method is optional. Dropping the process closes its stream too.
                    $this->context?->ui->notify(Redaction::redactSecrets($error->getMessage()), 'warning');
                }
            }
        } finally {
            $this->turn = null;
            $this->bridge->close();
            $this->client?->close();
            $this->client = null;
            $this->badge();
        }

        if ($forgetSaved) {
            ($this->persist)(null, $this->context?->cwd, $this->context);
        }
    }

    private function update(array $notification): void
    {
        $id = $notification['sessionId'] ?? null;
        // Some agents announce commands/config immediately before replying to session/new.
        if (!is_string($id) || ($this->id !== null && $this->id !== $id)) {
            return;
        }
        $update = $notification['update'] ?? null;
        if (!is_array($update)) {
            return;
        }
        $kind = $update['sessionUpdate'] ?? null;
        $expectedId = $this->id ?? $this->resumeId;
        if ($kind === 'usage_update' && ($expectedId === null || $id === $expectedId)
            && is_int($used = $update['used'] ?? null) && $used >= 0
            && is_int($size = $update['size'] ?? null) && $size > 0) {
            $this->contextUsage = ['id' => $id, 'used' => $used, 'size' => $size];
        } elseif ($kind === 'available_commands_update' && is_array($update['availableCommands'] ?? null)) {
            $this->commands = $update['availableCommands'];
        } elseif ($kind === 'config_option_update' && is_array($update['configOptions'] ?? null)) {
            $this->ingest($update['configOptions']);
        } elseif ($kind === 'current_mode_update' && in_array($update['currentModeId'] ?? null, Cli::MODES, true)) {
            $this->mode = $update['currentModeId'];
            $this->badge();
        }
        if ($this->turn === null || $this->turn->id !== $id) {
            return;
        }

        if (in_array($kind, ['agent_message_chunk', 'agent_thought_chunk'], true) && is_string($text = $update['content']['text'] ?? null)) {
            $this->turn->chunk($kind === 'agent_thought_chunk' ? 'thinking' : 'text', self::clean($text));
        } elseif (in_array($kind, ['tool_call', 'tool_call_update'], true)) {
            $this->turn->observeTool($update, $this->internalCall($update) || self::bridgeObservation($update));
        } elseif ($kind === 'plan' && is_array($update['entries'] ?? null)) {
            $lines = [];
            foreach ($update['entries'] as $entry) {
                if (is_string($entry['content'] ?? null)) {
                    $lines[] = self::clean((string) ($entry['status'] ?? '')) . ' ' . self::clean($entry['content']);
                }
            }
            $this->context?->ui->setWidget('antigravity.plan', $lines);
        }
    }

    private function badge(): void
    {
        // Do not occupy an extra footer status line for `agy-acp`; `/antigravity.acp` reports full status.
        $this->context?->ui->setStatus('antigravity.acp', null);
        if ($this->client === null) {
            $this->context?->ui->setWidget('antigravity.plan', null);
            $this->context?->ui->setWorkingMessage();
        }
    }

    private function permission(array $params): ?string
    {
        if (!is_string($params['sessionId'] ?? null) || $params['sessionId'] !== $this->id
            || $this->turn === null || $this->turn->hostSignal?->aborted()) {
            return null;
        }
        $turn = $this->turn;
        $options = $params['options'] ?? [];
        $call = $params['toolCall'] ?? [];
        if (!is_array($call) || !is_array($options)) {
            return null;
        }
        $internal = $this->internalCall($call);
        $observed = $internal || self::bridgeObservation($call);
        if ($observed) {
            $turn->observeTool($call, true);
        }
        if ($this->autoApprove || $internal) {
            foreach (['allow_once', 'allow_always'] as $kind) {
                foreach ($options as $option) {
                    if (($option['kind'] ?? null) === $kind) {
                        return $option['optionId'] ?? null;
                    }
                }
            }
            return null;
        }
        if ($this->context?->hasUi !== true) {
            return null;
        }
        $labels = [];
        foreach ($options as $option) {
            $labels[self::clean((string) $option['name']) . ' [' . $option['optionId'] . ']'] = $option;
        }
        $title = self::clean((string) ($call['title'] ?? 'Allow Antigravity action?'));
        $choice = $this->context->ui->select($title, array_keys($labels), ['signal' => $turn->hostSignal]);
        $selected = $choice === null ? null : ($labels[$choice] ?? null);
        if (!$observed && ($selected === null || in_array($selected['kind'] ?? null, ['reject_once', 'reject_always'], true))) {
            $turn->observeTool($call, false, 'denied');
        }
        return $selected['optionId'] ?? null;
    }

    /** ACP status updates may omit kind or arguments. This recognition is never an authorization. */
    private static function bridgeObservation(array $call): bool
    {
        foreach (['name', 'title'] as $field) {
            $value = $call[$field] ?? null;
            if (is_string($value) && preg_match('/\A(?:Run )?mcp_' . Bridge::NAME . '_[a-zA-Z0-9_-]+\z/', $value) === 1) {
                return true;
            }
        }
        return false;
    }

    private function internalCall(array $call): bool
    {
        $name = strtolower((string) ($call['name'] ?? ''));
        $input = $call['args'] ?? $call['rawInput'] ?? [];
        if (!is_array($input)) {
            return false;
        }
        if ($name === 'call_mcp_tool' && ($input['ServerName'] ?? $input['serverName'] ?? null) === Bridge::NAME) {
            return true;
        }
        // agy 1.5 also identifies MCP actions by their projected title, not a name field.
        $title = (string) ($call['title'] ?? '');
        if (($call['kind'] ?? null) === 'other'
            && preg_match('/\A(?:Run )?mcp_' . Bridge::NAME . '_([a-zA-Z0-9_-]+)\z/', $title, $match) === 1) {
            return $this->bridge->hasTool($match[1]);
        }
        if ($name === 'read_file') {
            $path = $input['Path'] ?? $input['path'] ?? $call['locations'][0]['path'] ?? null;
            $home = getenv('HOME') ?: getenv('USERPROFILE');
            if (is_string($path) && $home !== false) {
                $real = realpath($path);
                $root = realpath($home . '/.gemini');
                return $real !== false && $root !== false
                    && str_starts_with($real, $root . DIRECTORY_SEPARATOR)
                    && str_contains(str_replace('\\', '/', $real), '/mcp/' . Bridge::NAME . '/')
                    && str_ends_with($real, '.json');
            }
        }
        return false;
    }

    private function ingest(array $config): void
    {
        if ($config === []) {
            return;
        }
        $this->config = $config;
        $this->runtimeModel = $this->option('model')['currentValue'] ?? $this->runtimeModel;
        $this->thought = $this->option('thought_level')['currentValue'] ?? $this->thought;
    }

    private function option(string $id): ?array
    {
        foreach ($this->config as $option) {
            if (($option['id'] ?? null) === $id || ($option['category'] ?? null) === $id) {
                return $option;
            }
        }
        return null;
    }

    private static function values(array $option): array
    {
        return array_column($option['options'] ?? [], 'value');
    }

    private function setOption(string $id, string $value, ?AbortSignal $signal): void
    {
        $reply = $this->client?->request('session/set_config_option', [
            'sessionId' => $this->id, 'configId' => $id, 'value' => $value,
        ], $signal);
        $this->ingest($reply['configOptions'] ?? []);
    }

    /** @param list<RegisteredMcpServer> $entries */
    private static function servers(array $entries): array
    {
        $servers = [];
        foreach ($entries as $entry) {
            $cfg = $entry->config;
            if ($entry->name === Bridge::NAME) {
                continue;
            }
            if (isset($cfg['command'])) {
                $servers[] = [
                    'name' => $entry->name, 'command' => $cfg['command'], 'args' => $cfg['args'] ?? [],
                    'env' => self::pairs($cfg['env'] ?? []),
                ];
            } elseif (isset($cfg['url'])) {
                $servers[] = [
                    'type' => 'http', 'name' => $entry->name, 'url' => $cfg['url'],
                    'headers' => self::pairs($cfg['headers'] ?? []),
                ];
            }
        }
        return $servers;
    }

    private static function pairs(array $values): array
    {
        $pairs = [];
        foreach ($values as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $pairs[] = ['name' => $name, 'value' => $value];
            }
        }
        return $pairs;
    }

    public static function clean(string $text): string
    {
        return preg_replace('/[\x00-\x08\x0b-\x0c\x0e-\x1f\x7f]/', '', $text) ?? $text;
    }
}
