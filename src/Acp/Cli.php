<?php

declare(strict_types=1);

namespace PigAntigravity\Acp;

use Pig\Async\AbortSignal;
use Pig\Mcp\Transports\StdioTransport;
use Pig\Tui\Process;
use PigAntigravity\Redaction;
use RuntimeException;

/** The official executable is the only transport to Antigravity. */
final class Cli
{
    public const string MARKER = 'antigravity-acp';
    public const string BASE_URL = 'https://antigravity.google';
    public const string TRANSPORT = 'acp://agy';
    public const array MODES = ['default', 'accept-edits', 'auto', 'plan'];

    public static function env(string $suffix): ?string
    {
        foreach (['ANTIGRAVITY_', 'NOAGY_'] as $prefix) {
            $value = getenv($prefix . $suffix);
            if ($value !== false && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    public static function enabled(string $suffix): bool
    {
        return in_array(strtolower((string) self::env($suffix)), ['1', 'true', 'yes', 'on'], true);
    }

    public static function binary(): string
    {
        $bin = self::env('ACP_BIN') ?? 'agy';
        $home = getenv('HOME') ?: getenv('USERPROFILE');
        $paths = strpbrk($bin, '/\\') !== false ? [$bin] : array_map(
            static fn (string $dir): string => $dir . DIRECTORY_SEPARATOR . $bin,
            array_filter(explode(PATH_SEPARATOR, (string) getenv('PATH'))),
        );
        if ($bin === 'agy' && $home !== false) {
            $paths[] = $home . '/.local/bin/agy';
        }

        foreach ($paths as $path) {
            foreach (PHP_OS_FAMILY === 'Windows' ? [$path, $path . '.exe', $path . '.cmd'] : [$path] as $candidate) {
                if (is_file($candidate) && is_executable($candidate)) {
                    $resolved = realpath($candidate);
                    if ($resolved !== false) {
                        return $resolved;
                    }
                }
            }
        }

        throw new RuntimeException('Official `agy` CLI not found. Install it and run `agy login`, or set ANTIGRAVITY_ACP_BIN.');
    }

    public static function transport(string $cwd, bool $autoApprove = false, bool $restricted = false): StdioTransport
    {
        $args = ['acp', '--stdio'];
        if ($restricted || self::enabled('ACP_SANDBOX')) {
            $args[] = '--sandbox';
        }
        if ($autoApprove && !$restricted) {
            $args[] = '--dangerously-skip-permissions';
        }
        if (!$restricted) {
            foreach (explode(PATH_SEPARATOR, self::env('ACP_ADD_DIRS') ?? '') as $dir) {
                if (trim($dir) !== '') {
                    array_push($args, '--add-dir', trim($dir));
                }
            }
        }

        return new StdioTransport(self::binary(), $args, cwd: $cwd);
    }

    public static function accountRefused(\Throwable $error): bool
    {
        return preg_match('/tos.violation|terms of service|\bsuspend(?:ed|sion)\b|\b(?:401|403)\b/i', $error->getMessage()) === 1;
    }

    /** @param list<string> $args */    public static function run(array $args, ?AbortSignal $signal = null, float $timeout = 15.0): string
    {
        $signal?->throwIfAborted();
        [$code, $stdout, $stderr, $truncated] = Process::runAsync(
            [self::binary(), ...$args],
            $timeout,
            signal: $signal,
            maxBuffer: 1024 * 1024,
        );
        $signal?->throwIfAborted();
        if ($code !== 0 || $truncated) {
            throw new RuntimeException(Redaction::redactSecrets(
                'agy ' . implode(' ', $args) . ($truncated ? ' returned too much output' : " failed (exit {$code})")
                . (trim($stderr . $stdout) === '' ? '' : ': ' . trim($stderr !== '' ? $stderr : $stdout)),
            ));
        }

        return $stdout;
    }
}
