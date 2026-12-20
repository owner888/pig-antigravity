<?php

declare(strict_types=1);

namespace PigAntigravity\Acp;

use Pig\Ai\Api;
use Pig\Ai\Extension\RefreshModelsContext;
use Pig\Ai\Model;
use Pig\Ai\Models as ModelRegistry;
use Pig\Ai\Pricing;
use Pig\Ai\Timestamp;
use Pig\Async\AbortSignal;
use PigAntigravity\Grouping;
use PigAntigravity\Models;
use RuntimeException;
use Throwable;

/** agy models, with the upstream session/new probe if the command has no model rows. */
final class Catalog
{
    private const string API = 'antigravity-api';
    private array $routes = [];

    public function initial(): array
    {
        return $this->models(self::defaults());
    }

    public function refresh(RefreshModelsContext $ctx): void
    {
        if (!$ctx->allowNetwork) {
            $rows = $ctx->stored['models'] ?? [];
            // The old direct-HTTP catalogue contains runtime enums, not ACP models.
            if ($rows !== [] && count(array_filter($rows, static fn (array $row): bool => ($row['api'] ?? null) === self::API && ($row['baseUrl'] ?? null) === Cli::BASE_URL)) === count($rows)) {
                $models = $this->models($rows);
                ($ctx->publish)(null, fn () => $this->install($models, $rows));
            }
            return;
        }

        $result = self::group($this->discover($ctx->signal));
        $rows = [];
        foreach ($result['models'] as $row) {
            $rows[] = [
                ...$row, 'type' => 'chat', 'api' => self::API, 'provider' => Models::PROVIDER, 'baseUrl' => Cli::BASE_URL,
                'acpRoute' => $result['routing'][$row['id']],
            ];
        }
        $models = $this->models($rows);
        ($ctx->publish)(['models' => $rows, 'checkedAt' => Timestamp::nowMs()], fn () => $this->install($models, $rows));
    }

    public function runtimeId(string $base, ?string $thinking): string
    {
        $route = $this->routes[$base] ?? null;
        if ($route !== null) {
            return match ($thinking) {
                null => $route['defaultRequestId'],
                'off' => $route['off'],
                'max' => $route['routing']['xhigh'] ?? $route['defaultRequestId'],
                default => $route['routing'][$thinking] ?? $route['defaultRequestId'],
            };
        }
        $variant = match ($base) {
            'claude-opus-4-6', 'claude-sonnet-4-6' => 'thinking',
            'gpt-oss-120b' => 'medium',
            'gemini-3.8-flash', 'gemini-3.7-flash', 'gemini-3.6-flash', 'gemini-3.5-flash' => in_array($thinking, ['medium', 'high'], true) ? $thinking : 'low',
            'gemini-3.1-pro' => $thinking === 'high' ? 'high' : 'low',
            default => null,
        };

        return $variant === null ? $base : "{$base}-{$variant}";
    }

    public function discover(?AbortSignal $signal = null, ?string $cwd = null): array
    {
        $error = null;
        try {
            $models = self::parse(Cli::run(['models'], $signal));
            if ($models !== []) {
                return $models;
            }
        } catch (Throwable $failure) {
            $signal?->throwIfAborted();
            if (Cli::accountRefused($failure)) {
                throw $failure;
            }
            $error = $failure;
        }

        $cwd ??= getcwd() ?: throw new RuntimeException('Could not determine the Antigravity workspace');
        $client = new Client(Cli::transport($cwd, restricted: true));
        try {
            $client->initialize($signal);
            $reply = $client->request('session/new', ['cwd' => $cwd, 'mcpServers' => []], $signal);
            $models = $reply['models']['availableModels'] ?? [];
            if ($models === []) {
                throw new RuntimeException('Antigravity ACP returned an empty model list', previous: $error);
            }
            if (is_string($reply['sessionId'] ?? null)) {
                // Not all official CLI versions implement session/close; process exit also closes the probe.
                try {
                    $client->request('session/close', ['sessionId' => $reply['sessionId']], $signal, 3.0);
                } catch (RuntimeException $closeError) {
                    if ($closeError->getCode() !== -32601) {
                        throw $closeError;
                    }
                }
            }

            return $models;
        } finally {
            $client->close();
        }
    }

    public static function parse(string $stdout): array
    {
        $models = [];
        foreach (preg_split('/\R/u', $stdout) ?: [] as $line) {
            [$id, $name] = array_pad(array_map(trim(...), explode("\t", trim($line), 2)), 2, '');
            if ($name !== '' && preg_match('/\A[a-z0-9][a-z0-9_.-]*\z/i', $id) === 1 && !isset($models[$id])) {
                $models[$id] = ['modelId' => $id, 'name' => $name];
            }
        }
        return array_values($models);
    }

    public static function group(array $models): array
    {
        $raw = [];
        foreach ($models as $model) {
            $id = $model['modelId'] ?? '';
            $name = $model['name'] ?? $id;
            if (is_string($id) && $id !== '' && is_string($name)) {
                $raw[$id] = [
                    'displayName' => $name,
                    'supportsThinking' => preg_match('/-(low|medium|high|xhigh|extra-high|extra-low|minimal|thinking)$/', $id) === 1
                        || preg_match('/\((low|medium|high|xhigh|extra|thinking)\)/i', $name) === 1
                        || str_contains(strtolower("{$id} {$name}"), 'orchestrator'),
                    'supportsImages' => true,
                ];
            }
        }
        return Grouping::buildAntigravityCatalog($raw, ['models' => self::defaults(), 'routing' => []]);
    }

    private function install(array $models, array $rows): void
    {
        $this->routes = [];
        foreach ($rows as $row) {
            if (isset($row['acpRoute'])) {
                $this->routes[$row['id']] = $row['acpRoute'];
            }
        }
        ModelRegistry::replaceProvider(Models::PROVIDER, $models);
    }

    private function models(array $rows): array
    {
        return array_map(static function (array $row): Model {
            // Discovery caches availability and routing; bundled list prices can change independently.
            $cost = Models::cost($row['id']) ?? $row['cost'];
            return new Model(
                $row['id'], $row['name'], Api::Extension, Models::PROVIDER, Cli::BASE_URL,
                $row['contextWindow'], $row['maxTokens'], $row['reasoning'], $row['input'],
                new Pricing($cost['input'], $cost['output'], $cost['cacheRead'], $cost['cacheWrite']),
                thinkingLevelMap: $row['thinkingLevelMap'] ?? [],
            );
        }, $rows);
    }

    private static function defaults(): array
    {
        $list = [
            ['gemini-3.8-flash', 'Gemini 3.8 Flash', 1048576, 65536, ['low', 'medium', 'high']],
            ['gemini-3.7-flash', 'Gemini 3.7 Flash', 1048576, 65536, ['low', 'medium', 'high']],
            ['gemini-3.6-flash', 'Gemini 3.6 Flash', 1048576, 65536, ['low', 'medium', 'high']],
            ['claude-opus-4-6', 'Claude Opus 4.6', 250000, 64000, ['high']],
            ['claude-sonnet-4-6', 'Claude Sonnet 4.6', 200000, 64000, ['high']],
            ['gemini-3.1-pro', 'Gemini 3.1 Pro', 1048576, 65535, ['low', 'high']],
            ['gemini-3.5-flash', 'Gemini 3.5 Flash', 1048576, 65536, ['low', 'medium', 'high']],
            ['gpt-oss-120b', 'GPT-OSS 120B', 131072, 32768, ['medium']],
        ];
        return array_map(static fn (array $row): array => [
            'id' => $row[0], 'name' => $row[1], 'contextWindow' => $row[2], 'maxTokens' => $row[3],
            'reasoning' => true, 'input' => $row[0] === 'gpt-oss-120b' ? ['text'] : ['text', 'image'],
            'thinkingLevelMap' => array_replace(array_fill_keys(Model::THINKING_LEVELS, null), array_combine($row[4], $row[4])),
            'cost' => Models::cost($row[0]),
        ], $list);
    }
}
