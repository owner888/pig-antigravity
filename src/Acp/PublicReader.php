<?php

declare(strict_types=1);

namespace PigAntigravity\Acp;

use Closure;
use Pig\Ai\Http\ChunkedDecoder;
use Pig\Ai\Http\Http1Body;
use Pig\Ai\Http\ResponseBody;
use Pig\Async\AbortController;
use Pig\Async\AbortSignal;
use Pig\Async\Dns;
use Pig\Async\Loop;
use Pig\Async\Socket;
use PigAntigravity\Redaction;
use PigAntigravity\WebFetch\Document;
use PigAntigravity\WebFetch\Markdown;
use PigAntigravity\WebFetch\PublicUrl;
use PigAntigravity\WebFetch\SavedPage;
use PigAntigravity\WebFetch\Text;
use PigAntigravity\WebFetch\Turndown;
use PigAntigravity\WebFetch\Url;
use RuntimeException;
use Throwable;

/** Direct public-page reader. It dials exactly the public address it checked, on every hop. */
final class PublicReader
{
    private const int MAX_BYTES = 5 * 1024 * 1024;
    private const int MAX_REDIRECTS = 5;
    private const float TIMEOUT = 15.0;

    /** @param (Closure(Url, AbortSignal): array{int, array<string,string>, ResponseBody})|null $request fixture transport */
    public function __construct(private readonly ?Closure $request = null)
    {
    }

    public function read(string $input, bool $raw = false, ?AbortSignal $signal = null): array
    {
        $url = self::publicUrl($input);
        $controller = new AbortController();
        $signal?->throwIfAborted();
        $listener = $signal?->onAbort($controller->abort(...));
        $timer = Loop::get()->delay(self::TIMEOUT, static fn () => $controller->abort('Web fetch timed out'));

        try {
            for ($hop = 0; ; $hop++) {
                [$status, $headers, $body] = ($this->request ?? $this->get(...))($url, $controller->signal);
                if ($status < 300 || $status >= 400 || !isset($headers['location'])) {
                    break;
                }
                $body->close();
                if ($hop >= self::MAX_REDIRECTS) {
                    throw new RuntimeException('Too many redirects (>5).');
                }
                $next = Url::parse($headers['location'], $url->href());
                $url = self::publicUrl($next?->href() ?? '');
            }

            try {
                if ($status < 200 || $status >= 300) {
                    throw new RuntimeException("HTTP {$status} fetching " . Redaction::redactSecrets($url->href()));
                }
                $type = strtolower(explode(';', $headers['content-type'] ?? 'text/plain', 2)[0]);
                if ($type === 'application/pdf' || str_ends_with(strtolower($url->path), '.pdf')) {
                    throw new RuntimeException('PDF documents are not extracted by read_url_content.');
                }

                $text = '';
                foreach ($body as $chunk) {
                    if (strlen($text) + strlen($chunk) > self::MAX_BYTES) {
                        throw new RuntimeException('Public page exceeds the 5 MiB response limit');
                    }
                    $text .= $chunk;
                }
            } finally {
                $body->close();
            }
        } finally {
            Loop::get()->cancel($timer);
            if ($listener !== null) {
                $signal?->removeListener($listener);
            }
        }

        $bytes = strlen($text);
        $text = Text::repair($text);
        $safe = Redaction::redactSecrets($url->href());
        $title = '';
        $html = Markdown::looksLikeHtml($text, $type);
        if (!$raw && $html) {
            $document = Document::parse($text);
            $pageTitle = Text::clean(Document::first($document, '//title')?->textContent, 200);
            $title = $pageTitle === null ? '' : "Title: {$pageTitle}\n";
            foreach (Document::select($document, '//script|//style|//noscript|//template|//svg|//iframe|//header|//footer|//nav|//aside') as $node) {
                Document::remove($node);
            }
            $root = Document::first($document, '//main')
                ?? Document::first($document, '//*[@role="main"]')
                ?? Document::first($document, '//article')
                ?? Document::body($document);
            $content = $root === null ? '' : trim((string) preg_replace('/\n{3,}/', "\n\n", Turndown::convert($root)));
        } else {
            $content = $text;
        }
        $output = "URL: {$safe}\n{$title}Content-Type: {$type}\n\n{$content}";
        $limit = (int) (Cli::env('WEB_FETCH_MAX_CHARS') ?? 60000);
        $limit = $limit >= 1000 ? $limit : 60000;
        $saved = null;
        if (Text::length($output) > $limit) {
            $saved = SavedPage::save($raw ? $text : $output, $raw && $html ? 'html' : 'md');
            $note = $saved->note(Text::length($output));
            $output = Text::cap($output, $limit - Text::length($note)) . $note;
        }

        return [
            'content' => $output, 'url' => $safe, 'status' => $status, 'bytes' => $bytes,
            'truncated' => $saved !== null, 'fullOutputPath' => $saved?->path,
        ];
    }

    private static function publicUrl(string $raw): Url
    {
        $valid = PublicUrl::check($raw);
        if (!$valid['ok']) {
            throw new RuntimeException(PublicUrl::MESSAGES[$valid['reason']]);
        }
        return Url::parse($valid['url'])?->withoutFragment() ?? throw new RuntimeException('Invalid public URL');
    }

    /** @return array{int, array<string, string>, Http1Body} */
    private function get(Url $url, AbortSignal $signal): array
    {
        $host = trim($url->hostname(), '[]');
        $ip = Dns::resolve($host, self::TIMEOUT, $signal);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false || PublicUrl::isPrivateAddress($ip)
            || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            throw new RuntimeException('The URL resolves to a private or local network');
        }
        $tls = $url->scheme === 'https';
        $port = $url->port ?? ($tls ? 443 : 80);
        $socket = Socket::connect($ip, $port, timeout: self::TIMEOUT, signal: $signal);
        try {
            if ($tls) {
                $socket->enableTls($host, self::TIMEOUT, $signal);
            }
            $target = $url->path . ($url->query === null ? '' : '?' . $url->query);
            $authority = $url->hostname() . ($url->port === null ? '' : ':' . $port);
            $socket->write("GET {$target} HTTP/1.1\r\nHost: {$authority}\r\nConnection: close\r\n"
                . "User-Agent: pig-antigravity/0.17 (public-reader)\r\n"
                . "Accept: text/markdown, text/html, text/plain;q=0.9, application/json;q=0.8\r\n"
                . "Accept-Encoding: identity\r\n\r\n", self::TIMEOUT, $signal);
            $head = '';
            while (($end = strpos($head, "\r\n\r\n")) === false) {
                $chunk = $socket->read(8192, self::TIMEOUT, $signal);
                if ($chunk === null || strlen($head) > 65536) {
                    throw new RuntimeException('Invalid public HTTP response headers');
                }
                $head .= $chunk;
            }
            $lines = explode("\r\n", substr($head, 0, $end));
            if (preg_match('/^HTTP\/1\.[01] ([1-5]\d\d)(?: |$)/', array_shift($lines), $match) !== 1) {
                throw new RuntimeException('Invalid public HTTP response status');
            }
            $headers = [];
            foreach ($lines as $line) {
                [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
                $headers[strtolower($name)] = trim($value);
            }
            $chunked = strtolower($headers['transfer-encoding'] ?? '') === 'chunked';
            $length = $headers['content-length'] ?? '';
            $body = new Http1Body(
                $socket, substr($head, $end + 4), $chunked ? new ChunkedDecoder() : null,
                !$chunked && ctype_digit($length) ? (int) $length : null, self::TIMEOUT, $signal,
            );
            return [(int) $match[1], $headers, $body];
        } catch (Throwable $error) {
            $socket->close();
            throw $error;
        }
    }
}
