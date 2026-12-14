<?php

declare(strict_types=1);

namespace PigAntigravity\Test\Unit;

use PHPUnit\Framework\TestCase;
use Pig\Ai\Context;
use Pig\Ai\Extension\RefreshModelsContext;
use Pig\Ai\Http\ResponseBody;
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
                $result = new ToolResultMessage($call->id, $call->name, [new TextContent('host result')]);
                $second = $provider->stream($model, Transcript::normalizeContext(new Context([$user, $first, $result], tools: [$tool, $image])), $opts)->result()->await();
                self::assertSame(StopReason::Stop, $second->stopReason, $second->errorMessage ?? '');
                self::assertSame('answer host result (1, high)', $second->content[0]->text);
                self::assertSame(5, $second->usage->output);
                self::assertSame('plan', $session->snapshot()['commands'][0]['name']);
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
                $session->reset(forgetSaved: true);
                $fresh = $provider->stream($model, $context, new SimpleStreamOptions())->result()->await();
                self::assertStringContainsString('[User]: earlier', $fresh->content[1]->text);
                self::assertStringNotContainsString('Never forward this', $fresh->content[1]->text);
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
            } finally {
                $session->reset();
            }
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
}
