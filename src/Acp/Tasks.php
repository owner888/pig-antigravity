<?php

declare(strict_types=1);

namespace PigAntigravity\Acp;

use Closure;
use Pig\Async\AbortSignal;
use Pig\Async\Async;
use Pig\Async\Deferred;
use Pig\Async\Loop;
use PigAntigravity\Redaction;
use RuntimeException;
use Throwable;

/** The idle-reaped, least-privilege ACP helper for explicit search and image tasks. */
final class Tasks
{
    private ?Client $client = null;
    private ?string $session = null;
    private ?string $cwd = null;
    private ?string $idle = null;
    private ?Deferred $tail = null;
    private array $config = [];
    private ?Closure $update = null;
    private array $allowed = [];
    private array $referenceFiles = [];

    public function search(
        string $query,
        string $cwd,
        array $urls = [],
        bool $thinking = false,
        ?string $instruction = null,
        ?AbortSignal $signal = null,
        ?Closure $status = null,
    ): string {
        $query = trim($query);
        if ($query === '') {
            throw new RuntimeException('Search query is required.');
        }
        $prompt = "Use your `search_web` tool to research the query and return a compact evidence brief with Markdown source links.\n"
            . "Do not edit files or run shell commands.\n\nQuery: {$query}";
        if ($instruction !== null && trim($instruction) !== '') {
            $prompt .= "\nDirective: " . trim($instruction);
        }
        if ($urls !== []) {
            $prompt .= "\nRelevant URLs / domains to focus on: " . implode(', ', $urls);
        }
        $result = $this->run($prompt, $cwd, ['search_web'], $thinking, $signal, $status);
        return $result['text'] !== '' ? $result['text'] : throw new RuntimeException('Antigravity ACP search returned an empty response.');
    }

    public function run(
        string $prompt,
        string $cwd,
        array $allowed,
        bool $thinking = false,
        ?AbortSignal $signal = null,
        ?Closure $status = null,
        array $referenceFiles = [],
    ): array {
        $previous = $this->tail;
        $lock = $this->tail = new Deferred();
        $abort = null;
        try {
            $previous?->future->await();
            $signal?->throwIfAborted();
            $this->clearIdle();
            if ($this->client?->alive() !== true || $cwd !== $this->cwd) {
                $this->close();
                $client = new Client(
                    Cli::transport($cwd, restricted: true),
                    fn (array $params) => ($this->update)?->__invoke($params),
                    $this->permission(...),
                );
                $this->client = $client;
                $client->initialize($signal);
                $created = $client->request('session/new', ['cwd' => $cwd, 'mcpServers' => []], $signal);
                $this->session = $created['sessionId'] ?? throw new RuntimeException('Antigravity helper returned no session ID');
                $this->cwd = $cwd;
                $this->config = $created['configOptions'] ?? [];
                $this->set('model', 'gemini-4-hydrogen', $signal);
            }
            $this->set('thought_level', $thinking ? 'high' : 'low', $signal);
            $this->allowed = $allowed;
            $this->referenceFiles = $referenceFiles;
            $chunks = '';
            $outputs = [];
            $this->update = function (array $params) use (&$chunks, &$outputs, $status): void {
                if (($params['sessionId'] ?? null) !== $this->session) {
                    return;
                }
                $update = $params['update'] ?? [];
                $kind = $update['sessionUpdate'] ?? null;
                if ($kind === 'agent_message_chunk' && is_string($text = $update['content']['text'] ?? null)) {
                    $chunks .= Session::clean($text);
                    if (strlen($chunks) > 1024 * 1024) {
                        throw new RuntimeException('Antigravity helper output is too large');
                    }
                } elseif ($kind === 'tool_call' && is_string($update['title'] ?? null)) {
                    $status?->__invoke(Session::clean($update['title']));
                } elseif ($kind === 'tool_call_update' && isset($update['rawOutput']) && count($outputs) < 64) {
                    $out = $update['rawOutput'];
                    $outputs[] = substr(is_string($out) ? $out : json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 0, 65536);
                }
            };
            $client = $this->client ?? throw new RuntimeException('Antigravity helper is not running');
            $id = $this->session ?? throw new RuntimeException('Antigravity helper has no session');
            $abort = $signal?->onAbort(static function () use ($client, $id): void {
                Async::spawn(static function () use ($client, $id): void {
                    try {
                        $client->cancel($id);
                    } catch (Throwable) {
                        $client->close();
                    }
                });
            });
            $result = $client->request('session/prompt', [
                'sessionId' => $id, 'prompt' => [['type' => 'text', 'text' => $prompt]],
            ], $signal, 300.0);
            if (($result['stopReason'] ?? null) === 'cancelled') {
                throw new RuntimeException('Antigravity ACP task cancelled');
            }

            return ['text' => trim($chunks), 'outputs' => $outputs];
        } catch (Throwable $error) {
            $this->close();
            throw new RuntimeException(Redaction::redactSecrets($error->getMessage()), 0, $error);
        } finally {
            if ($abort !== null) {
                $signal?->removeListener($abort);
            }
            $this->allowed = $this->referenceFiles = [];
            $this->update = null;
            if ($this->client !== null) {
                $this->idle = Loop::get()->delay(300, fn () => Async::spawn($this->close(...)));
            }
            $lock->complete(null);
            if ($this->tail === $lock) {
                $this->tail = null;
            }
        }
    }

    public function close(): void
    {
        $this->clearIdle();
        $client = $this->client;
        $id = $this->session;
        $this->client = null;
        $this->session = null;
        $this->cwd = null;
        $this->allowed = $this->config = $this->referenceFiles = [];
        $this->update = null;
        if ($client !== null) {
            try {
                if ($id !== null && $client->alive()) {
                    $client->request('session/close', ['sessionId' => $id], timeout: 3.0);
                }
            } catch (Throwable $error) {
                // The optional close RPC can be rejected by older versions; process exit still tears down.
                \Pig\CodingAgent\Logger::warning('Antigravity helper close: ' . Redaction::redactSecrets($error->getMessage()));
            } finally {
                $client->close();
            }
        }
    }

    private function clearIdle(): void
    {
        if ($this->idle !== null) {
            Loop::get()->cancel($this->idle);
            $this->idle = null;
        }
    }

    private function permission(array $params): ?string
    {
        if (($params['sessionId'] ?? null) !== $this->session || $this->session === null) {
            return null;
        }
        $tool = $params['toolCall'] ?? [];
        $name = strtolower(trim((string) ($tool['name'] ?? $tool['title'] ?? $tool['kind'] ?? '')));
        if (str_starts_with($name, 'run ')) {
            $name = substr($name, 4);
        }
        if (!in_array($name, $this->allowed, true)) {
            return null;
        }
        if ($name === 'read_file') {
            $args = $tool['rawInput'] ?? $tool['args'] ?? [];
            $path = $args['Path'] ?? $args['path'] ?? $tool['locations'][0]['path'] ?? null;
            if (!is_string($path) || !in_array(realpath($path), $this->referenceFiles, true)) {
                return null;
            }
        }
        // Never persist a grant from one warm helper task into the next.
        foreach ($params['options'] ?? [] as $option) {
            if (($option['kind'] ?? null) === 'allow_once') {
                return $option['optionId'] ?? null;
            }
        }
        return null;
    }

    private function set(string $kind, string $value, ?AbortSignal $signal): void
    {
        foreach ($this->config as $option) {
            if (($option['id'] ?? null) !== $kind && ($option['category'] ?? null) !== $kind) {
                continue;
            }
            if (in_array($value, array_column($option['options'] ?? [], 'value'), true)
                && ($option['currentValue'] ?? null) !== $value) {
                $result = $this->client?->request('session/set_config_option', [
                    'sessionId' => $this->session, 'configId' => $option['id'], 'value' => $value,
                ], $signal);
                if (!empty($result['configOptions'])) {
                    $this->config = $result['configOptions'];
                }
            }
            return;
        }
    }
}
