<?php

declare(strict_types=1);

namespace PigAntigravity\Acp;

use Closure;
use Pig\Agent\AgentToolResult;
use Pig\Agent\ToolExecutionEndEvent;
use Pig\Agent\ToolExecutionStartEvent;
use Pig\Agent\ToolExecutionUpdateEvent;
use Pig\Ai\TextContent;
use Pig\CodingAgent\Logger;
use Pig\CodingAgent\ToolExecutionRenderer;
use Pig\CodingAgent\Tools\Shell;
use PigAntigravity\Redaction;
use Throwable;

/** Render ACP observations only. Arguments and results belong to the official Agent. */
final class NativeToolCards
{
    private const array TERMINAL = ['completed', 'failed', 'cancelled', 'denied', 'incomplete'];

    /** @var array<string, array{name: string, status: string}> */
    private array $calls = [];

    /** @var array<string, true> Pig's native runner owns these cards, including later status-only updates. */
    private array $hidden = [];

    private bool $closed = false;

    public function __construct(private readonly ToolExecutionRenderer $renderer)
    {
    }

    public function observe(array $call, bool $internal, ?string $overrideStatus = null): void
    {
        $id = $call['toolCallId'] ?? null;
        if ($this->closed || !is_string($id) || $id === '' || isset($this->hidden[$id])) {
            return;
        }
        if ($internal) {
            $this->hidden[$id] = true;
            return;
        }

        $status = $overrideStatus ?? $call['status'] ?? null;
        if ($status !== null && !in_array($status, ['pending', 'in_progress', ...self::TERMINAL], true)) {
            return;
        }
        $known = $this->calls[$id] ?? null;
        if ($known !== null) {
            if ($status === null || $status === $known['status'] || in_array($known['status'], self::TERMINAL, true)) {
                return;
            }
            $name = $known['name'];
        } else {
            $title = $call['title'] ?? $call['name'] ?? null;
            if (!is_string($title)) {
                return;
            }
            $title = trim(str_replace(["\r", "\n", "\t"], ' ', Shell::sanitize(Redaction::redactSecrets($title))));
            if ($title === '') {
                return;
            }
            $name = 'agy/' . mb_substr($title, 0, 200, 'UTF-8');
            $this->render(fn () => $this->renderer->start(new ToolExecutionStartEvent('acp:' . $id, $name, [])));
        }

        $status ??= 'pending';
        $this->calls[$id] = ['name' => $name, 'status' => $status];
        if (in_array($status, self::TERMINAL, true)) {
            $this->finish('acp:' . $id, $name, $status);
        } else {
            $result = new AgentToolResult([new TextContent('Status: ' . $status)]);
            $this->render(fn () => $this->renderer->update(new ToolExecutionUpdateEvent('acp:' . $id, $name, [], $result)));
        }
    }

    public function close(bool $cancelled): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        foreach ($this->calls as $id => $call) {
            if (!in_array($call['status'], self::TERMINAL, true)) {
                $this->finish('acp:' . $id, $call['name'], $cancelled ? 'cancelled' : 'incomplete');
            }
        }
    }

    private function finish(string $id, string $name, string $status): void
    {
        $failed = $status !== 'completed';
        $result = new AgentToolResult($failed ? [new TextContent('Status: ' . $status)] : [], isError: $failed);
        $this->render(fn () => $this->renderer->finish(new ToolExecutionEndEvent($id, $name, $result, $failed)));
    }

    private function render(Closure $event): void
    {
        try {
            $event();
        } catch (Throwable $error) {
            // A display failure must not close the ACP connection or fail the model turn.
            Logger::warning('Antigravity tool card: ' . Redaction::redactSecrets($error->getMessage()));
        }
    }
}
