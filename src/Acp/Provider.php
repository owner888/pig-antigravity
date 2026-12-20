<?php

declare(strict_types=1);

namespace PigAntigravity\Acp;

use Pig\Ai\AssistantMessage;
use Pig\Ai\DoneEvent;
use Pig\Ai\ErrorEvent;
use Pig\Ai\Extension\StreamApi;
use Pig\Ai\Model;
use Pig\Ai\Providers\AssistantMessageBuilder;
use Pig\Ai\SimpleStreamOptions;
use Pig\Ai\StartEvent;
use Pig\Ai\StopReason;
use Pig\Ai\StreamOptions;
use Pig\Ai\TextContent;
use Pig\Ai\TextDeltaEvent;
use Pig\Ai\TextEndEvent;
use Pig\Ai\TextStartEvent;
use Pig\Ai\ThinkingDeltaEvent;
use Pig\Ai\ThinkingEndEvent;
use Pig\Ai\ThinkingStartEvent;
use Pig\Ai\ToolCallDeltaEvent;
use Pig\Ai\ToolCallEndEvent;
use Pig\Ai\ToolCallStartEvent;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\TranscriptContext;
use Pig\Ai\Usage;
use Pig\Ai\UserMessage;
use Pig\Ai\Utils\AssistantMessageEventStream;
use Pig\Ai\Utils\Transcript;
use Pig\Async\AbortError;
use Pig\Async\Async;
use PigAntigravity\Redaction;
use RuntimeException;
use Throwable;

/** Upstream acp/provider.ts: one agy agent prompt continues across native provider tool rounds. */
final class Provider implements StreamApi
{
    private array $diagnostics = [];

    public function __construct(private readonly Session $session)
    {
    }

    #[\Override]
    public function translate(Model $model, ?SimpleStreamOptions $options, string $apiKey): StreamOptions
    {
        $options ??= new SimpleStreamOptions();
        return new SimpleStreamOptions(...array_replace($options->baseArgs(), [
            'apiKey' => Cli::MARKER,
            'reasoning' => $options->reasoning,
            'toolChoice' => $options->toolChoice,
        ]));
    }

    #[\Override]
    public function stream(Model $model, TranscriptContext $context, StreamOptions $options): AssistantMessageEventStream
    {
        $stream = new AssistantMessageEventStream();
        Async::spawn(fn () => $this->run($stream, $model, $context, $options));
        return $stream;
    }

    public function diagnostics(): array
    {
        return $this->diagnostics;
    }

    private function run(AssistantMessageEventStream $stream, Model $model, TranscriptContext $context, StreamOptions $options): void
    {
        $builder = new AssistantMessageBuilder($model);
        $turn = null;
        $oneOffClose = null;
        $signal = $options->signal;
        $block = null;
        $type = null;
        $start = hrtime(true);
        $stop = StopReason::Stop;
        $closeBlock = static function () use (&$block, &$type, $builder, $stream): void {
            if ($block !== null) {
                $args = [$block, $builder->textOf($block), $builder->snapshot()];
                $stream->push($type === 'text' ? new TextEndEvent(...$args) : new ThinkingEndEvent(...$args));
                $block = null;
            }
        };

        try {
            $signal?->throwIfAborted();
            if (self::isStatelessOneOff($context, $options)) {
                $oneOff = $this->beginOneOff($model, $context, $options);
                $turn = $oneOff['turn'];
                $oneOffClose = $oneOff['close'];
            } else {
                $turn = $this->begin($model, $context, $options);
            }
            if ($signal?->aborted()) {
                $turn->cancel($signal->reason());
            }
            $stream->push(new StartEvent($builder->snapshot()));
            while (true) {
                [$kind, $value] = $turn->next();
                $signal?->throwIfAborted();
                if ($kind === 'text' || $kind === 'thinking') {
                    if ($kind !== $type || $block === null) {
                        $closeBlock();
                        $type = $kind;
                        $block = $kind === 'text' ? $builder->startText($builder->nextWire()) : $builder->startThinking($builder->nextWire());
                        $args = [$block, $builder->snapshot()];
                        $stream->push($kind === 'text' ? new TextStartEvent(...$args) : new ThinkingStartEvent(...$args));
                    }
                    $builder->append($block, 'text', $value);
                    $args = [$block, $value, $builder->snapshot()];
                    $stream->push($kind === 'text' ? new TextDeltaEvent(...$args) : new ThinkingDeltaEvent(...$args));
                    continue;
                }
                $closeBlock();

                if ($kind === 'tools') {
                    foreach ($value as $call) {
                        $index = $builder->startToolCall($builder->nextWire(), $call->id, $call->name);
                        $stream->push(new ToolCallStartEvent($index, $builder->snapshot()));
                        $json = json_encode((object) $call->arguments, JSON_THROW_ON_ERROR);
                        $builder->setJson($index, $json);
                        $stream->push(new ToolCallDeltaEvent($index, $json, $builder->snapshot()));
                        $stream->push(new ToolCallEndEvent($index, $call, $builder->snapshot()));
                    }
                    $stop = StopReason::ToolUse;
                } elseif ($kind === 'error') {
                    throw $value;
                } else {
                    $stop = match ($value['stopReason'] ?? null) {
                        'max_tokens' => StopReason::Length,
                        'cancelled' => StopReason::Aborted,
                        default => StopReason::Stop,
                    };
                    if (is_array($usage = $value['usage'] ?? null)) {
                        $input = (int) ($usage['inputTokens'] ?? 0);
                        $thought = (int) ($usage['thoughtTokens'] ?? 0);
                        $output = (int) ($usage['outputTokens'] ?? 0) + $thought;
                        $read = (int) ($usage['cachedReadTokens'] ?? 0);
                        $write = (int) ($usage['cachedWriteTokens'] ?? 0);
                        $builder->setUsage(new Usage(
                            $input, $output, $read, $write, (int) ($usage['totalTokens'] ?? ($input + $output + $read + $write)),
                            reasoning: isset($usage['thoughtTokens']) ? $thought : null,
                        ));
                    }
                    if ($oneOffClose === null) {
                        $this->session->end($turn, !$stop->isFailure());
                    }
                }
                break;
            }
        } catch (Throwable $error) {
            $closeBlock();
            $stop = $signal?->aborted() || $error instanceof AbortError ? StopReason::Aborted : StopReason::Error;
            $builder->setErrorMessage(Redaction::redactSecrets($error->getMessage()));
            if ($turn !== null) {
                $turn->cancel('Antigravity ACP turn ended before the host could consume the result');
                if ($oneOffClose === null) {
                    $this->session->end($turn, false);
                }
            }
        } finally {
            if ($oneOffClose !== null) {
                $oneOffClose();
            }
        }

        $builder->setStopReason($stop);
        $message = $builder->snapshot();
        $this->diagnostics['latencyMs'] = (int) round((hrtime(true) - $start) / 1_000_000);
        $this->diagnostics['error'] = $message->errorMessage;
        $this->diagnostics['status'] = $stop->isFailure() ? null : 200;
        $stream->push($stop->isFailure() ? new ErrorEvent($stop, $message) : new DoneEvent($stop, $message));
        $stream->end();
    }

    /**
     * Compaction, branch summaries, translations and bug-report helpers call `completeSummarization()`
     * outside the agent loop with `cacheRetention: 'none'`, a fresh random `sessionId`, one user prompt
     * and zero tools. Run those in an isolated ephemeral ACP session instead of the main conversation.
     */
    private static function isStatelessOneOff(TranscriptContext $context, StreamOptions $options): bool
    {
        if ($options->cacheRetention !== 'none') {
            return false;
        }
        $nonSystem = Transcript::withoutInitialSystemMessage($context->messages);
        return count($nonSystem) === 1
            && $nonSystem[0] instanceof UserMessage
            && Transcript::getCurrentTools($context->messages) === [];
    }

    /** @return array{turn: Turn, close: \Closure(): void, model: string} */
    private function beginOneOff(Model $model, TranscriptContext $context, StreamOptions $options): array
    {
        $nonSystem = Transcript::withoutInitialSystemMessage($context->messages);
        /** @var UserMessage $user */
        $user = $nonSystem[0];
        $blocks = Turn::blocks($user->content);
        if ($blocks === []) {
            $blocks[] = ['type' => 'text', 'text' => ''];
        }
        $system = Transcript::getInitialSystemMessage($context->messages);
        $systemPrompt = $system !== null ? $system->content : null;
        $effort = $options instanceof SimpleStreamOptions ? $options->reasoning?->value : null;
        $started = $this->session->beginOneOff($model, $effort, $systemPrompt, $blocks, $options->signal);
        $this->diagnostics['model'] = $started['model'];

        return $started;
    }

    private function begin(Model $model, TranscriptContext $context, StreamOptions $options): Turn
    {
        $this->session->assertOwner($options->sessionId);
        $messages = $context->messages;
        $results = [];
        for ($i = count($messages) - 1; $i >= 0 && $messages[$i] instanceof ToolResultMessage; $i--) {
            $results[] = $messages[$i];
        }
        $active = $this->session->turn();
        if ($active !== null && $active->hostSignal === $options->signal && $active->resume(array_reverse($results))) {
            return $active;
        }
        if ($active !== null) {
            if ($active->hostSignal !== $options->signal && !$active->finished()) {
                throw new RuntimeException('Antigravity ACP is already handling another turn.');
            }
            $active->cancel('Superseded by a new Antigravity ACP turn');
            $this->session->end($active, false);
        }

        $index = null;
        $count = 0;
        foreach ($messages as $i => $message) {
            if ($message instanceof UserMessage) {
                $index = $i;
                $count++;
            }
        }
        if ($index === null) {
            throw new RuntimeException('Antigravity ACP requires a user message to send.');
        }
        if ($this->session->syncedTurns() > 0 && $count <= $this->session->syncedTurns()) {
            $this->session->reset();
        }
        $fresh = $this->session->ensure(Transcript::getCurrentTools($messages), $options->signal);
        $effort = $options instanceof SimpleStreamOptions ? $options->reasoning?->value : null;
        $this->diagnostics['model'] = $this->session->select($model, $effort, $options->signal);
        $blocks = Turn::blocks($messages[$index]->content);
        if ($blocks === []) {
            $blocks[] = ['type' => 'text', 'text' => ''];
        }
        if ($fresh && ($handoff = self::handoff(array_slice($messages, 0, $index))) !== null) {
            array_unshift($blocks, ['type' => 'text', 'text' => $handoff]);
        }

        return $this->session->begin($blocks, $count, $options->signal);
    }

    private static function handoff(array $messages): ?string
    {
        $budget = 12000;
        $lines = [];
        foreach (array_reverse($messages) as $message) {
            if (!$message instanceof UserMessage && !$message instanceof AssistantMessage) {
                continue;
            }
            $content = is_string($message->content) ? $message->content : implode("\n", array_map(
                static fn (TextContent $text): string => $text->text,
                array_filter($message->content, static fn (mixed $block): bool => $block instanceof TextContent),
            ));
            $entry = ($message instanceof UserMessage ? '[User]: ' : '[Assistant]: ') . substr(Session::clean($content), 0, 1500);
            if (strlen($entry) > $budget) {
                break;
            }
            if ($content !== '') {
                $lines[] = $entry;
                $budget -= strlen($entry);
            }
        }

        return $lines === [] ? null : implode("\n\n", [
            '<pig_conversation_context>',
            'The following prior conversation turns occurred in pig before this Antigravity ACP session started:',
            ...array_reverse($lines),
            '</pig_conversation_context>',
        ]);
    }
}
