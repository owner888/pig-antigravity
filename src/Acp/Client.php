<?php

declare(strict_types=1);

namespace PigAntigravity\Acp;

use Closure;
use Pig\Async\AbortSignal;
use Pig\Async\Async;
use Pig\Async\Deferred;
use Pig\Async\Loop;
use Pig\Mcp\Protocol\JsonRpc;
use Pig\Mcp\Transports\McpTransport;
use PigAntigravity\Redaction;
use RuntimeException;
use Throwable;

/** ACP control requests and callbacks over pig's existing JSON-RPC stdio transport. */
final class Client
{
    private int $sequence = 0;
    private bool $closed = false;
    /** @var array<int, Deferred> */
    private array $pending = [];

    public function __construct(
        private readonly McpTransport $transport,
        private readonly ?Closure $update = null,
        private readonly ?Closure $permission = null,
    ) {
    }

    public function initialize(?AbortSignal $signal = null): array
    {
        $signal?->throwIfAborted();
        $this->transport->onMessage($this->receive(...));
        $this->transport->onError($this->fail(...));
        $this->transport->onClose(fn () => $this->fail(new RuntimeException('Antigravity ACP connection closed')));
        $this->transport->start();
        $result = $this->request('initialize', [
            'protocolVersion' => 1,
            'clientCapabilities' => ['fs' => ['readTextFile' => false, 'writeTextFile' => false], 'terminal' => false],
            'clientInfo' => ['name' => 'pig-antigravity', 'version' => '0.17.0'],
        ], $signal);
        if (($result['protocolVersion'] ?? null) !== 1) {
            throw new RuntimeException('Unsupported Antigravity ACP protocol version');
        }

        return $result;
    }

    public function request(string $method, array $params, ?AbortSignal $signal = null, ?float $timeout = 20.0): array
    {
        $signal?->throwIfAborted();
        if ($this->closed) {
            throw new RuntimeException('Antigravity ACP connection closed');
        }

        $id = ++$this->sequence;
        $wait = $this->pending[$id] = new Deferred();
        $timer = $timeout === null ? null : Loop::get()->delay($timeout, static function () use ($wait, $method): void {
            if (!$wait->isComplete()) {
                $wait->error(new RuntimeException("Antigravity ACP {$method} timed out"));
            }
        });
        $abort = $signal?->onAbort(static function (string $reason) use ($wait): void {
            if (!$wait->isComplete()) {
                $wait->error(new \Pig\Async\AbortError($reason));
            }
        });

        try {
            $this->transport->send(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object) $params], $signal);
            $result = $wait->future->await();
            if ($result !== null && !JsonRpc::isObject($result)) {
                throw new RuntimeException("Invalid Antigravity ACP {$method} response");
            }

            return $result ?? [];
        } finally {
            unset($this->pending[$id]);
            if ($timer !== null) {
                Loop::get()->cancel($timer);
            }
            if ($abort !== null) {
                $signal?->removeListener($abort);
            }
        }
    }

    public function cancel(string $id): void
    {
        if (!$this->closed) {
            $this->transport->send(['jsonrpc' => '2.0', 'method' => 'session/cancel', 'params' => ['sessionId' => $id]]);
        }
    }

    public function alive(): bool
    {
        return !$this->closed;
    }

    public function close(): void
    {
        $this->fail(new RuntimeException('Antigravity ACP connection closed'));
        $this->transport->close();
    }

    private function fail(Throwable $error): void
    {
        $this->closed = true;
        foreach ($this->pending as $wait) {
            if (!$wait->isComplete()) {
                $wait->error($error);
            }
        }
    }

    private function receive(array $message): void
    {
        try {
            if (JsonRpc::isResponse($message)) {
                $wait = is_int($message['id']) ? ($this->pending[$message['id']] ?? null) : null;
                if ($wait !== null && !$wait->isComplete()) {
                    if (isset($message['error'])) {
                        $wait->error(new RuntimeException(Redaction::redactSecrets($message['error']['message']), (int) $message['error']['code']));
                    } else {
                        $wait->complete($message['result']);
                    }
                }
            } elseif (JsonRpc::isNotification($message) && $message['method'] === 'session/update' && is_array($message['params'] ?? null)) {
                ($this->update)?->__invoke($message['params']);
            } elseif (JsonRpc::isRequest($message)) {
                Async::spawn(fn () => $this->answer($message));
            }
        } catch (Throwable $error) {
            $this->fail($error);
        }
    }

    private function answer(array $message): void
    {
        try {
            if ($message['method'] !== 'session/request_permission') {
                $reply = ['error' => ['code' => JsonRpc::METHOD_NOT_FOUND, 'message' => 'Unsupported ACP method']];
            } else {
                $params = $message['params'] ?? [];
                $selected = ($this->permission)?->__invoke($params);
                $outcome = ['outcome' => 'cancelled'];
                foreach ($params['options'] ?? [] as $option) {
                    if (is_string($selected) && ($option['optionId'] ?? null) === $selected) {
                        $outcome = ['outcome' => 'selected', 'optionId' => $selected];
                        break;
                    }
                }
                $reply = ['result' => ['outcome' => $outcome]];
            }
            if (!$this->closed) {
                $this->transport->send(['jsonrpc' => '2.0', 'id' => $message['id'], ...$reply]);
            }
        } catch (Throwable $error) {
            $this->fail($error);
        }
    }
}
