<?php

declare(strict_types=1);

namespace PigAntigravity\Acp;

use Pig\Ai\ImageContent;
use Pig\Ai\TextContent;
use Pig\Ai\ToolCall;
use Pig\Ai\ToolResultMessage;
use Pig\Async\AbortController;
use Pig\Async\AbortError;
use Pig\Async\AbortSignal;
use Pig\Async\Async;
use Pig\Async\Deferred;
use Pig\Async\Loop;
use RuntimeException;
use Throwable;

/** One live agy prompt, potentially spanning several of pig's native tool rounds. */
final class Turn
{
    private readonly AbortController $controller;
    /** @var array<string, Deferred> calls issued by this prompt only */
    private array $pending = [];
    private array $events = [];
    private array $batch = [];
    private ?string $batchTimer = null;
    private ?Deferred $reader = null;
    private bool $finished = false;
    private ?string $abortListener = null;

    public function __construct(
        private readonly Client $client,
        public readonly string $id,
        public readonly int $userTurns,
        public readonly ?AbortSignal $hostSignal,
        private readonly ?NativeToolCards $nativeCards,
    ) {
        $this->controller = new AbortController();
    }

    public function start(array $blocks): void
    {
        $this->abortListener = $this->hostSignal?->onAbort(function (string $reason): void {
            Async::spawn(fn () => $this->cancel($reason));
        });
        Async::spawn(function () use ($blocks): void {
            try {
                $result = $this->client->request(
                    'session/prompt',
                    ['sessionId' => $this->id, 'prompt' => $blocks],
                    $this->controller->signal,
                    timeout: null,
                );
                $this->finish('done', $result);
            } catch (Throwable $error) {
                $this->finish('error', $error);
            }
        });
    }

    public function tool(string $name, array $arguments): array
    {
        $this->controller->signal->throwIfAborted();
        if ($this->finished) {
            throw new RuntimeException('No active Antigravity ACP tool round');
        }
        $id = 'agy-' . bin2hex(random_bytes(12));
        $wait = $this->pending[$id] = new Deferred();
        $this->batch[] = new ToolCall($id, $name, $arguments);
        $this->batchTimer ??= Loop::get()->delay(0.035, function (): void {
            $this->batchTimer = null;
            $calls = $this->batch;
            $this->batch = [];
            $this->emit('tools', $calls);
        });

        return $wait->future->await();
    }

    /** @param list<ToolResultMessage> $results */
    public function resume(array $results): bool
    {
        $matched = false;
        foreach ($results as $result) {
            $wait = $this->pending[$result->toolCallId] ?? null;
            if ($wait !== null) {
                $matched = true;
                unset($this->pending[$result->toolCallId]);
                if (!$wait->isComplete()) {
                    $wait->complete(['content' => self::blocks($result->content), 'isError' => $result->isError]);
                }
            }
        }

        return $matched;
    }

    public static function blocks(string|array $content): array
    {
        if (is_string($content)) {
            $content = [new TextContent($content)];
        }
        $blocks = [];
        foreach ($content as $block) {
            if ($block instanceof TextContent) {
                $blocks[] = ['type' => 'text', 'text' => $block->text];
            } elseif ($block instanceof ImageContent) {
                $blocks[] = ['type' => 'image', 'data' => $block->data, 'mimeType' => $block->mimeType];
            }
        }

        return $blocks;
    }

    public function observeTool(array $call, bool $internal, ?string $status = null): void
    {
        $this->nativeCards?->observe($call, $internal, $status);
    }

    public function chunk(string $kind, string $text): void    {
        if (!$this->finished && $text !== '') {
            $this->emit($kind, $text);
        }
    }

    public function next(): array
    {
        while ($this->events === []) {
            $reader = $this->reader = new Deferred();
            $reader->future->await();
        }

        return array_shift($this->events);
    }

    public function finished(): bool
    {
        return $this->finished;
    }

    public function cancel(string $reason): void
    {
        if ($this->finished) {
            return;
        }
        $error = new AbortError($reason);
        $this->controller->abort($reason);
        $this->finish('error', $error);
        try {
            $this->client->cancel($this->id);
        } catch (Throwable) {
            // An exiting child may close stdin just before cancellation. The turn is already stopped.
            $this->client->close();
        }
    }

    private function finish(string $type, array|Throwable $result): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;
        if ($this->abortListener !== null) {
            $this->hostSignal?->removeListener($this->abortListener);
            $this->abortListener = null;
        }
        if ($this->batchTimer !== null) {
            Loop::get()->cancel($this->batchTimer);
            $this->batchTimer = null;
        }
        $this->batch = [];
        foreach ($this->pending as $wait) {
            if (!$wait->isComplete()) {
                $wait->error(new RuntimeException('Antigravity ACP prompt closed before receiving a tool result'));
            }
        }
        $this->nativeCards?->close($result instanceof AbortError || (is_array($result) && ($result['stopReason'] ?? null) === 'cancelled'));
        // Retain only the tool IDs until pig's next stream can collect the terminal error.
        $this->emit($type, $result);
    }

    private function emit(string $type, mixed $payload): void
    {
        $this->events[] = [$type, $payload];
        $reader = $this->reader;
        $this->reader = null;
        $reader?->complete(null);
    }
}
