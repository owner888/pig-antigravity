<?php

declare(strict_types=1);

namespace PigAntigravity\Test\Unit;

use PHPUnit\Framework\TestCase;
use Pig\Ai\Context;
use Pig\Ai\Extension\RefreshModelsContext;
use Pig\Ai\Http\ResponseBody;
use Pig\Ai\Models;
use Pig\Ai\Pricing;
use Pig\Ai\ReasoningEffort;
use Pig\Ai\SimpleStreamOptions;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\TextDeltaEvent;
use Pig\Ai\ThinkingContent;
use Pig\Ai\Tool;
use Pig\Ai\ToolCall;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\UserMessage;
use Pig\Ai\Utils\Transcript;
use Pig\Async\AbortController;
use Pig\Async\Async;
use Pig\CodingAgent\CodingAgent;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\ExtensionToolExecutionRenderer;
use Pig\CodingAgent\Rpc\RpcToolExecutionRenderer;
use Pig\CodingAgent\Session\Compaction;
use Pig\CodingAgent\Session\CustomMessage;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Session\ToolExecutionRecord;
use PigAntigravity\Acp\Catalog;
use PigAntigravity\Acp\Cli;
use PigAntigravity\Acp\Credits;
use PigAntigravity\Acp\Images;
use PigAntigravity\Acp\Login;
use PigAntigravity\Acp\Provider;
use PigAntigravity\Acp\PublicReader;
use PigAntigravity\Acp\Session;
use PigAntigravity\Acp\Tasks;
use PigAntigravity\Acp\Usage;
use PigAntigravity\WebFetch\Url;
use RuntimeException;

final class AcpTest extends TestCase
{
    private string $executable;
    private string|false $previous;

    #[\Override]
    protected function setUp(): void
    {
        $this->previous = getenv('ANTIGRAVITY_ACP_BIN');
        $this->executable = getenv('HOME') . '/agy-' . bin2hex(random_bytes(6));
        $fixture = file_get_contents(dirname(__DIR__) . '/fixtures/agy.php');
        file_put_contents($this->executable, '#!' . PHP_BINARY . "\n" . $fixture);
        chmod($this->executable, 0o700);
        putenv('ANTIGRAVITY_ACP_BIN=' . $this->executable);
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv($this->previous === false ? 'ANTIGRAVITY_ACP_BIN' : 'ANTIGRAVITY_ACP_BIN=' . $this->previous);
        unlink($this->executable);
    }

    public function testTheAcpPromptStaysAliveAcrossNativeToolRounds(): void
    {
        Async::run(function (): void {
            $catalog = new Catalog();
            $session = new Session(static fn (): array => [], static function (): void {}, $catalog);
            $events = $records = [];
            $session->context(self::cardContext($events, $records));
            $provider = new Provider($session);
            $user = new UserMessage('use the tool');
            $tool = new Tool('fixture_tool', 'Echo the input', [
                'type' => 'object', 'properties' => ['text' => ['type' => 'string']],
            ]);
            $image = new Tool('generate_image', 'Native equivalent', ['type' => 'object']);
            $model = $catalog->initial()[0];
            $model = new \Pig\Ai\Model('gemini-4-neon', 'Neon', $model->api, $model->provider, $model->baseUrl, 128000, 8192);
            $opts = new SimpleStreamOptions(reasoning: ReasoningEffort::High, signal: (new AbortController())->signal);
            try {
                $first = $provider->stream($model, Transcript::normalizeContext(new Context([$user], tools: [$tool, $image])), $opts)->result()->await();
                self::assertSame(StopReason::ToolUse, $first->stopReason, $first->errorMessage ?? '');
                self::assertInstanceOf(ThinkingContent::class, $first->content[0]);
                $call = $first->content[1];
                self::assertInstanceOf(ToolCall::class, $call);
                self::assertSame(['text' => 'echoed'], $call->arguments);
                self::assertSame('ACP context: 32,000 / 1,000,000 tokens (3.2%)', $session->contextUsageLine());
                self::assertSame(
                    ['tool_execution_start', 'tool_execution_update', 'tool_execution_update'],
                    array_column($events, 'type'),
                    'The native card starts before pig runs its own tool, which gets no observation card.',
                );
                self::assertSame('agy/Search documentation', $events[0]['toolName']);
                self::assertSame('Status: in_progress', $events[2]['partialResult']['content'][0]['text']);
                self::assertSame([], $records, 'The native card stays open across the pig tool round.');
                $result = new ToolResultMessage($call->id, $call->name, [new TextContent('host result')]);
                $second = $provider->stream($model, Transcript::normalizeContext(new Context([$user, $first, $result], tools: [$tool, $image])), $opts)->result()->await();
                self::assertSame(StopReason::Stop, $second->stopReason, $second->errorMessage ?? '');
                self::assertSame('answer host result (1, high)', $second->content[0]->text);
                self::assertSame(5, $second->usage->output);
                self::assertSame('plan', $session->snapshot()['commands'][0]['name']);
                self::assertCount(4, $events, 'A repeated completion and a late host update must not render more cards.');
                self::assertSame('tool_execution_end', $events[3]['type']);
                self::assertSame($events[0]['toolCallId'], $events[3]['toolCallId']);
                self::assertFalse($events[3]['isError']);
                self::assertSame([], (array) $events[0]['args']);
                self::assertCount(1, $records);
                self::assertSame([], CodingAgent::toLlm($records));
                self::assertStringNotContainsString('fixture payload not for display', json_encode([$events, $records], JSON_THROW_ON_ERROR));
                $replayed = [];
                self::assertTrue(ToolExecutionRecord::replay($records[0], new RpcToolExecutionRenderer(
                    static function (array $event) use (&$replayed): void {
                        $replayed[] = $event;
                    },
                )));
                self::assertEquals([$events[0], $events[3]], $replayed);
            } finally {
                $session->reset();
            }
        });
    }

    public function testResumingDoesNotReplayPriorTurnsAndAResetDoes(): void
    {
        Async::run(function (): void {
            $catalog = new Catalog();
            $session = new Session(static fn (): array => [], static function (): void {}, $catalog);
            $provider = new Provider($session);
            $session->restore('previous-fixture-session');
            $model = new \Pig\Ai\Model('gemini-4-neon', 'Neon', \Pig\Ai\Api::Extension, 'antigravity', Cli::BASE_URL, 128000, 8192);
            $context = Transcript::normalizeContext(new Context([new UserMessage('earlier'), new UserMessage('next')], systemPrompt: 'Never forward this.'));
            try {
                $resumed = $provider->stream($model, $context, new SimpleStreamOptions())->result()->await();
                self::assertSame(StopReason::Stop, $resumed->stopReason, $resumed->errorMessage ?? '');
                self::assertSame('resumed:1:next', $resumed->content[1]->text);
                self::assertSame('ACP context: 48,000 / 1,000,000 tokens (4.8%)', $session->contextUsageLine());
                $session->reset(forgetSaved: true);
                self::assertSame('ACP context: not reported', $session->contextUsageLine());
                $fresh = $provider->stream($model, $context, new SimpleStreamOptions())->result()->await();
                self::assertStringContainsString('[User]: earlier', $fresh->content[1]->text);
                self::assertStringNotContainsString('Never forward this', $fresh->content[1]->text);
            } finally {
                $session->reset();
            }
        });
    }

    public function testUsageReportedDuringSessionCreationIsAvailableBeforeTheFirstPrompt(): void
    {
        Async::run(function (): void {
            $session = new Session(static fn (): array => [], static function (): void {}, new Catalog());
            try {
                self::assertSame('ACP context: not reported', $session->contextUsageLine());
                self::assertTrue($session->ensure());
                self::assertSame('ACP context: 0 / 1,000,000 tokens (0.0%)', $session->contextUsageLine());
            } finally {
                $session->reset();
            }
        });
    }

    public function testARejectedResumeKeepsTheBindingUntilExplicitlyReset(): void
    {
        Async::run(function (): void {
            $catalog = new Catalog();
            $saved = [];
            $session = new Session(static fn (): array => [], static function (?string $id) use (&$saved): void {
                $saved[] = $id;
            }, $catalog);
            $session->restore('fixture-unavailable');
            $provider = new Provider($session);
            $model = $catalog->initial()[0];
            $context = Transcript::normalizeContext(new Context([new UserMessage('continue where we left off')]));
            try {
                for ($attempt = 0; $attempt < 2; $attempt++) {
                    $result = $provider->stream($model, $context, new SimpleStreamOptions())->result()->await();
                    self::assertSame(StopReason::Error, $result->stopReason);
                    self::assertStringContainsString('Saved conversation not found', $result->errorMessage ?? '');
                    self::assertStringContainsString('/antigravity.acp reset', $result->errorMessage ?? '');
                    self::assertSame([], $result->content);
                    self::assertSame('fixture-unavailable', $session->snapshot()['sessionId']);
                    self::assertSame([], $saved);
                    self::assertSame('ACP context: not reported', $session->contextUsageLine());
                }
                $session->reset(forgetSaved: true);
                self::assertSame([null], $saved);
                $fresh = $provider->stream($model, $context, new SimpleStreamOptions())->result()->await();
                self::assertSame(StopReason::Stop, $fresh->stopReason, $fresh->errorMessage ?? '');
                self::assertSame('fresh:1:continue where we left off', $fresh->content[1]->text);
                self::assertCount(2, $saved);
            } finally {
                $session->reset();
            }
        });
    }

    public function testStoppingAStreamingTurnCancelsTheOfficialPrompt(): void
    {
        Async::run(function (): void {
            $catalog = new Catalog();
            $session = new Session(static fn (): array => [], static function (): void {}, $catalog);
            $events = $records = [];
            $session->context(self::cardContext($events, $records));
            $provider = new Provider($session);
            $signal = new AbortController();
            try {
                $stream = $provider->stream(
                    $catalog->initial()[0],
                    Transcript::normalizeContext(new Context([new UserMessage('hold prompt')])),
                    new SimpleStreamOptions(signal: $signal->signal),
                );
                foreach ($stream as $event) {
                    if ($event instanceof TextDeltaEvent) {
                        $signal->abort('stopped by user');
                    }
                }
                $message = $stream->result()->await();
                self::assertSame(StopReason::Aborted, $message->stopReason);
                self::assertStringContainsString('stopped by user', $message->errorMessage ?? '');
                self::assertNull($session->turn());
                self::assertCount(1, $records);
                self::assertCount(3, $events);
                self::assertSame('Status: cancelled', $events[2]['result']['content'][0]['text']);
                self::assertTrue($events[2]['isError']);
            } finally {
                $session->reset();
            }
        });
    }

    public function testNativePermissionRefusalFinishesTheStatusCardOnce(): void
    {
        Async::run(function (): void {
            $catalog = new Catalog();
            $session = new Session(static fn (): array => [], static function (): void {}, $catalog);
            $events = $records = [];
            $session->context(self::cardContext($events, $records));
            try {
                $provider = new Provider($session);
                $stream = $provider->stream(
                    $catalog->initial()[0],
                    Transcript::normalizeContext(new Context([new UserMessage('fixture permission request')])),
                    new SimpleStreamOptions(),
                );
                $message = $stream->result()->await();
                self::assertSame(StopReason::Stop, $message->stopReason, $message->errorMessage ?? '');
                self::assertSame('cancelled', $message->content[0]->text, 'The no-op UI rejects permission.');
                self::assertSame(['tool_execution_start', 'tool_execution_end'], array_column($events, 'type'));
                self::assertSame('Status: denied', $events[1]['result']['content'][0]['text']);
                self::assertCount(1, $records);
            } finally {
                $session->reset();
            }
        });
    }

    private static function cardContext(array &$events, array &$records): ExtensionContext
    {
        return new ExtensionContext(getcwd(), hasUi: true, toolExecutionRenderer: static function (bool $persist) use (&$events, &$records): ExtensionToolExecutionRenderer {
            self::assertTrue($persist);
            return new ExtensionToolExecutionRenderer(
                new RpcToolExecutionRenderer(static function (array $event) use (&$events): void {
                    $events[] = $event;
                }),
                static fn (): bool => true,
                static function (CustomMessage $record) use (&$records): void {
                    $records[] = $record;
                },
            );
        });
    }

    public function testCatalogueLoginQuotaAndScopedHelperOnlyUseTheOfficialCli(): void
    {
        Async::run(function (): void {
            $catalog = new Catalog();
            $published = null;
            $catalog->refresh(new RefreshModelsContext(null, null,
                static function (array $rows, \Closure $update) use (&$published): bool {
                    $published = $rows;
                    return true;
                }, true, (new AbortController())->signal,
            ));
            self::assertSame('gemini-4-neon', $published['models'][0]['id']);
            self::assertSame(['input' => 3.0, 'output' => 15.0, 'cacheRead' => 0.15, 'cacheWrite' => 3.0], $published['models'][0]['cost']);
            self::assertSame('gemini-4-neon-high', $published['models'][0]['acpRoute']['routing']['high']);
            $login = new Login();
            $marker = $login->login(static function (): void {}, static fn (): ?string => null);
            self::assertSame(Cli::MARKER, $marker?->access);
            self::assertSame(0.75, Usage::fetch()->groups[0]->meters[0]->remaining);

            $tasks = new Tasks();
            try {
                self::assertSame('selected', $tasks->search('fixture query', getcwd()));
                self::assertSame('cancelled', $tasks->search('denied query', getcwd()));
            } finally {
                $tasks->close();
            }
        });
    }

    public function testCachedNeonUsesItsOwnPriceWithoutRediscovery(): void
    {
        $catalog = new Catalog();
        $group = Catalog::group([['modelId' => 'gemini-4-neon-high', 'name' => 'Gemini Neon (High)']]);
        $row = [
            ...$group['models'][0],
            'api' => 'antigravity-api', 'baseUrl' => Cli::BASE_URL,
            'acpRoute' => $group['routing']['gemini-4-neon'],
            'cost' => ['input' => 0.75, 'output' => 3.75, 'cacheRead' => 0.075, 'cacheWrite' => 0.75],
        ];

        try {
            $catalog->refresh(new RefreshModelsContext(null, ['models' => [$row]],
                static function (?array $data, \Closure $install): bool {
                    self::assertNull($data, 'Offline restore must not rewrite the store.');
                    $install();
                    return true;
                }, false, (new AbortController())->signal,
            ));
            self::assertEquals(new Pricing(3.0, 15.0, 0.15, 3.0), Models::find('antigravity', 'gemini-4-neon')?->pricing);
            self::assertSame('gemini-4-neon-high', $catalog->runtimeId('gemini-4-neon', 'high'));
        } finally {
            Models::forgetProvider('antigravity');
        }
    }

    public function testImageTaskCopiesOnlyAValidatedImageIntoTheProject(): void
    {
        Async::run(function (): void {
            $directory = getenv('HOME');
            $helper = new Tasks();
            try {
                $image = (new Images($helper))->generate('draw a square', $directory, '1:1', 'fixture-result.png');
                self::assertSame('image/png', $image['mimeType']);
                self::assertSame(base64_decode($image['data'], true), file_get_contents($image['savedPath']));
                self::assertSame(realpath($directory) . '/fixture-result.png', $image['savedPath']);
            } finally {
                $helper->close();
                foreach (['fixture-result.png', 'fixture-raw-image.png'] as $file) {
                    if (is_file($directory . '/' . $file)) {
                        unlink($directory . '/' . $file);
                    }
                }
            }
        });
    }

    public function testPublicReaderRefusesLocalAddressesBeforeConnecting(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('private or local');
        Async::run(static fn () => (new PublicReader())->read('http://127.0.0.1/'));
    }

    public function testPublicReaderConvertsHtmlAndRedactsItsPublicSource(): void
    {
        $html = '<html><head><title>Example</title></head><body><nav>Ignore</nav><main><h1>Headline</h1><p>Text</p></main></body></html>';
        $reader = new PublicReader(static fn () => [200, ['content-type' => 'text/html'], self::body($html)]);
        $result = Async::run(static fn () => $reader->read('https://example.com/?token=fake-private-value'));
        self::assertStringContainsString("Title: Example\nContent-Type: text/html\n\n# Headline\n\nText", $result['content']);
        self::assertStringNotContainsString('fake-private-value', $result['content']);
        self::assertStringNotContainsString('Ignore', $result['content']);
        self::assertFalse($result['truncated']);
    }

    public function testPublicReaderRechecksRedirectsBeforeOpeningAnotherConnection(): void
    {
        $visited = [];
        $reader = new PublicReader(static function (Url $url) use (&$visited): array {
            $visited[] = $url->href();
            return [302, ['location' => 'http://169.254.169.254/'], self::body('')];
        });
        try {
            Async::run(static fn () => $reader->read('https://example.com/start'));
            self::fail('The redirect must not be followed');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('private or local', $error->getMessage());
            self::assertSame(['https://example.com/start'], $visited);
        }
    }

    private static function body(string $text): ResponseBody
    {
        return new class ($text) extends ResponseBody {
            public function __construct(private readonly string $text)
            {
            }

            #[\Override]
            public function getIterator(): \Generator
            {
                yield $this->text;
            }

            #[\Override]
            public function close(): void
            {
            }
        };
    }

    public function testExplicitCreditsChangeOtherOfficialSettingsInPlace(): void
    {
        Credits::set(true);
        $path = Credits::path();
        try {
            file_put_contents($path, '{"useG1Credits":true,"other":{"preserved":true}}');
            Credits::set(false);
            self::assertFalse(Credits::enabled());
            self::assertSame(['useG1Credits' => false, 'other' => ['preserved' => true]], json_decode(file_get_contents($path), true));
        } finally {
            unlink($path);
        }
    }

    public function testStatelessSummarizationRunsInIsolatedEphemeralSessionWithoutBreakingOwnership(): void
    {
        Async::run(function (): void {
            $catalog = new Catalog();
            $persisted = [];
            $session = new Session(
                static fn (): array => [],
                static function (?string $id, ?string $cwd) use (&$persisted): void {
                    $persisted[] = $id;
                },
                $catalog,
            );
            $store = SessionManager::previewOf(getcwd() ?: '.', []);
            $ownerId = $store->id;
            $session->context(new ExtensionContext(getcwd() ?: '.', store: $store));
            $provider = new Provider($session);
            $model = new \Pig\Ai\Model('gemini-4-neon', 'Neon', \Pig\Ai\Api::Extension, 'antigravity', Cli::BASE_URL, 128000, 8192);
            try {
                // 1. Main conversation turn binds the ACP session.
                $main = $provider->stream(
                    $model,
                    Transcript::normalizeContext(new Context([new UserMessage('hello main')])),
                    new SimpleStreamOptions(sessionId: $ownerId),
                )->result()->await();
                self::assertSame(StopReason::Stop, $main->stopReason, $main->errorMessage ?? '');
                self::assertSame(1, $session->syncedTurns());
                self::assertCount(1, $persisted);
                $boundAcpId = $session->snapshot()['sessionId'];
                $boundUsage = $session->contextUsageLine();

                // 2. Normal turn from another pig conversation is still rejected.
                $foreign = $provider->stream(
                    $model,
                    Transcript::normalizeContext(new Context([new UserMessage('foreign turn')])),
                    new SimpleStreamOptions(sessionId: 'different-pig-session'),
                )->result()->await();
                self::assertSame(StopReason::Error, $foreign->stopReason);
                self::assertSame('Antigravity ACP cannot share an agent session across pig conversations.', $foreign->errorMessage);

                // 3. Compaction / overflow summarization (cacheRetention: none + fresh random UUID, 0 tools)
                // runs in an isolated ephemeral ACP session and leaves the main session untouched.
                $summary = Compaction::completeSummarization(
                    $model,
                    Compaction::buildSummarizationContext('summarize conversation'),
                    new SimpleStreamOptions(apiKey: Cli::MARKER),
                    streamFn: $provider->stream(...),
                );
                self::assertSame(StopReason::Stop, $summary->stopReason, $summary->errorMessage ?? '');
                self::assertStringContainsString('fresh:1:summarize conversation', $summary->content[1]->text);
                self::assertSame($boundAcpId, $session->snapshot()['sessionId']);
                self::assertSame(1, $session->syncedTurns());
                self::assertSame($boundUsage, $session->contextUsageLine());
                self::assertCount(1, $persisted, 'Ephemeral summarization must never persist over the main binding.');

                // 4. Ephemeral summarization rejects any tool permission requests.
                $denied = Compaction::completeSummarization(
                    $model,
                    Compaction::buildSummarizationContext('permission'),
                    new SimpleStreamOptions(apiKey: Cli::MARKER),
                    streamFn: $provider->stream(...),
                );
                self::assertSame(StopReason::Stop, $denied->stopReason, $denied->errorMessage ?? '');
                self::assertSame('cancelled', $denied->content[0]->text);
            } finally {
                $session->reset();
            }
        });
    }
}
