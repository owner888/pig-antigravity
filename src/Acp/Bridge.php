<?php

declare(strict_types=1);

namespace PigAntigravity\Acp;

use Closure;
use Pig\Ai\Tool;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Web\Connection;
use Pig\Mcp\Protocol\JsonRpc;
use RuntimeException;
use Throwable;

/** An authenticated, session-scoped MCP bridge; it never executes a tool itself. */
final class Bridge
{
    public const string NAME = 'pig';
    private const int BODY_LIMIT = 1024 * 1024;

    /** @var resource|null */
    private $listener = null;
    private ?string $watcher = null;
    private ?string $token = null;
    private ?string $url = null;
    /** @var array<int, Connection> */
    private array $connections = [];
    /** @var array<string, Tool> */
    private array $tools = [];

    /** @param Closure(string, array): array $call */
    public function __construct(private readonly Closure $call)
    {
    }

    /** @param list<Tool> $tools */
    public function setTools(array $tools): void
    {
        $this->tools = [];
        foreach ($tools as $tool) {
            $this->tools[$tool->name] = $tool;
        }
    }

    public function descriptor(): array
    {
        if ($this->listener === null) {
            $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
            if ($socket === false) {
                throw new RuntimeException('Could not listen for ACP tools: ' . $error);
            }
            $address = stream_socket_get_name($socket, false);
            if ($address === false) {
                fclose($socket);
                throw new RuntimeException('Could not get the ACP bridge address');
            }
            stream_set_blocking($socket, false);
            $this->listener = $socket;
            $this->token = bin2hex(random_bytes(32));
            $this->url = 'http://' . $address . '/mcp';
            $this->watcher = Loop::get()->onReadable($socket, $this->accept(...));
        }

        return ['type' => 'http', 'name' => self::NAME, 'url' => $this->url, 'headers' => [
            ['name' => 'Authorization', 'value' => 'Bearer ' . $this->token],
        ]];
    }

    public function hasTool(string $name): bool
    {
        return isset($this->tools[$name]);
    }

    public function close(): void
    {
        if ($this->watcher !== null) {
            Loop::get()->cancel($this->watcher);
            $this->watcher = null;
        }
        foreach ($this->connections as $connection) {
            $connection->close();
        }
        if (is_resource($this->listener)) {
            fclose($this->listener);
        }
        $this->listener = null;
        $this->token = null;
        $this->url = null;
        $this->tools = [];
    }

    private function accept(): void
    {
        if (!is_resource($this->listener)) {
            return;
        }
        set_error_handler(static fn (): bool => true);
        try {
            $socket = stream_socket_accept($this->listener, 0);
        } finally {
            restore_error_handler();
        }
        if ($socket === false) {
            return;
        }
        $connection = new Connection(
            $socket,
            onMessage: function (Connection $connection, mixed $request): void {
                $this->handle($connection, $request);
            },
            onClose: function (Connection $connection): void {
                unset($this->connections[spl_object_id($connection)]);
            },
            onError: static fn (Connection $connection) => $connection->close(),
        );
        $this->connections[spl_object_id($connection)] = $connection;
        $connection->setReadableWatcher(Loop::get()->onReadable($socket, $connection->onReadable(...)));
    }

    private function handle(Connection $connection, array $request): void
    {
        $headers = $request['headers'];
        if ($this->token === null || isset($headers['origin'])
            || !hash_equals('Bearer ' . $this->token, (string) ($headers['authorization'] ?? ''))) {
            self::reply($connection, 403);
        } elseif ($request['path'] !== '/mcp') {
            self::reply($connection, 404);
        } elseif ($request['method'] !== 'POST') {
            self::reply($connection, 405);
        } elseif (strlen($request['body']) > self::BODY_LIMIT) {
            self::reply($connection, 413);
        } else {
            $message = json_decode($request['body'], true);
            if (!JsonRpc::isRequest($message) && !JsonRpc::isNotification($message)) {
                self::reply($connection, 400);
                return;
            }
            if (JsonRpc::isNotification($message)) {
                self::reply($connection, 202);
                return;
            }
            // Revoke an accepted request if its connection's session closes before it dispatches.
            $token = $this->token;
            Async::spawn(function () use ($connection, $message, $token): void {
                if ($connection->isClosed() || $this->token !== $token) {
                    return;
                }
                try {
                    $response = ['result' => $this->dispatch($message)];
                } catch (Throwable $error) {
                    $response = ['error' => ['code' => -32602, 'message' => $error->getMessage()]];
                }
                if (!$connection->isClosed()) {
                    self::reply($connection, 200, [
                        'jsonrpc' => '2.0', 'id' => $message['id'], ...$response,
                    ]);
                }
            });
        }
    }

    private function dispatch(array $message): array|object
    {
        return match ($message['method']) {
            'initialize' => [
                'protocolVersion' => in_array($message['params']['protocolVersion'] ?? null, ['2025-03-26', '2025-06-18', '2025-11-25'], true)
                    ? $message['params']['protocolVersion'] : '2025-03-26',
                'capabilities' => ['tools' => (object) []],
                'serverInfo' => ['name' => 'pig-antigravity-tools', 'version' => '0.17.0'],
            ],
            'ping' => (object) [],
            'tools/list' => ['tools' => array_values(array_map(static function (Tool $tool): array {
                $schema = ['type' => 'object', ...$tool->parameters];
                $schema['properties'] = (object) ($schema['properties'] ?? []);
                return ['name' => $tool->name, 'description' => $tool->description, 'inputSchema' => $schema];
            }, $this->tools))],
            'tools/call' => $this->callTool($message['params'] ?? []),
            default => throw new RuntimeException('Unsupported MCP bridge method'),
        };
    }

    private function callTool(array $params): array
    {
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];
        if (!is_string($name) || !isset($this->tools[$name]) || !JsonRpc::isObject($arguments)) {
            throw new RuntimeException('Unknown pig tool or invalid arguments');
        }

        return ($this->call)($name, $arguments);
    }

    private static function reply(Connection $connection, int $status, ?array $body = null): void
    {
        $connection->sendResponse(
            $status,
            ['Connection' => 'close', 'Content-Type' => 'application/json'],
            $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
        );
        $connection->closeAfterSend();
    }
}
