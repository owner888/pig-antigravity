<?php

declare(strict_types=1);

namespace PigAntigravity;

use Pig\CodingAgent\Config;
use RuntimeException;

/**
 * Google One AI credit overages — pi-antigravity 0.13's `utils/credits.ts`.
 *
 * A subscription's quota pools run out; an account that has bought AI credits can have a request
 * spend those instead, when the request says so (`enabledCreditTypes: ["GOOGLE_ONE_AI"]`). That is
 * the person's money, so it is **off unless they turned it on**: an environment variable, their
 * own extension override, legacy user settings file, or the official CLI's settings, in that order.
 *
 * The developer's choice: the explicit command owns `antigravity-credits.json` instead of mutating
 * the host's settings manager. Legacy values remain readable; project settings never enable spending.
 * Reads come from disk, so a successful explicit change is visible immediately in every process.
 */
final class Credits
{
    /** What a request carries when overages are on. */
    public const array CREDIT_TYPES = ['GOOGLE_ONE_AI'];

    private const array TRUE_WORDS = ['1', 'true', 'yes', 'on', 'enable', 'enabled'];

    private const array FALSE_WORDS = ['0', 'false', 'no', 'off', 'disable', 'disabled'];

    /**
     * pi-antigravity's `getCreditsStatus()`.
     *
     * @param string|null $pigSettings the person's settings file; `Config::home()`'s when null
     * @param string|null $cliSettings the official CLI's; `~/.gemini/antigravity-cli/settings.json` when null
     * @param string|null $overridePath extension-owned override file, beside $pigSettings by default
     * @return array{enabled: bool, source: 'env'|'extension_settings'|'pig_settings'|'antigravity_settings'|'default', detail: string}
     */
    public static function status(?string $pigSettings = null, ?string $cliSettings = null, ?string $overridePath = null): array
    {
        // 1. The environment: `ANTIGRAVITY_USE_CREDITS`, `ANTIGRAVITY_USE_G1_CREDITS`, `USE_G1_CREDITS`.
        $bare = getenv('USE_G1_CREDITS');
        $env = Discovery::env('USE_CREDITS') ?? Discovery::env('USE_G1_CREDITS') ?? (is_string($bare) ? $bare : null);

        if ($env !== null) {
            $word = strtolower(trim($env));
            $isTrue = in_array($word, self::TRUE_WORDS, true);

            if ($isTrue || in_array($word, self::FALSE_WORDS, true)) {
                return ['enabled' => $isTrue, 'source' => 'env', 'detail' => "Environment variable (ANTIGRAVITY_USE_CREDITS={$env})"];
            }
        }

        // An explicit command writes only this extension-owned user preference. A malformed
        // override is off, rather than falling through to an older enabled preference.
        $pigSettings ??= Config::home() . '/settings.json';
        $overridePath ??= dirname($pigSettings) . '/antigravity-credits.json';
        if (file_exists($overridePath) || is_link($overridePath)) {
            $override = self::readObject($overridePath);
            $value = $override['useG1Credits'] ?? null;
            return [
                'enabled' => $value === true,
                'source' => 'extension_settings',
                'detail' => is_bool($value)
                    ? '~/.pig/agent/antigravity-credits.json (useG1Credits: ' . ($value ? 'true' : 'false') . ')'
                    : 'Invalid Antigravity credits preference (disabled)',
            ];
        }

        // Legacy pig settings, read-only: `useG1Credits`, `useCredits`, nested variants.
        $pig = self::readObject($pigSettings);
        $nested = is_array($pig['antigravity'] ?? null) ? $pig['antigravity'] : [];

        foreach ([['useG1Credits', $pig], ['useCredits', $pig], ['useCredits', $nested, 'antigravity.'], ['useG1Credits', $nested, 'antigravity.']] as $ask) {
            $value = $ask[1][$ask[0]] ?? null;

            if (is_bool($value)) {
                return ['enabled' => $value, 'source' => 'pig_settings', 'detail' => '~/.pig/agent/settings.json (' . ($ask[2] ?? '') . $ask[0] . ': ' . ($value ? 'true' : 'false') . ')'];
            }
        }

        // 3. The Antigravity CLI's own settings.
        $cli = self::readObject($cliSettings ?? self::cliSettingsPath());

        foreach ([true, false] as $state) {
            if (($cli['useG1Credits'] ?? null) === $state || ($cli['useAiCredits'] ?? null) === $state) {
                return ['enabled' => $state, 'source' => 'antigravity_settings', 'detail' => '~/.gemini/antigravity-cli/settings.json (useG1Credits: ' . ($state ? 'true' : 'false') . ')'];
            }
        }

        return ['enabled' => false, 'source' => 'default', 'detail' => 'Default (disabled; enable with /antigravity.credits on)'];
    }

    /** pi-antigravity's `isCreditsEnabled()`. */
    public static function enabled(): bool
    {
        return self::status()['enabled'];
    }

    /**
     * Explicit user preference, with upstream's existing official CLI synchronization: update
     * its file only when it already exists and parses. Never write the host's settings.json.
     */
    public static function set(bool $enabled, ?string $overridePath = null, ?string $cliSettings = null): void
    {
        $overridePath ??= Config::home() . '/antigravity-credits.json';
        $directory = dirname($overridePath);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException("Could not create {$directory}");
        }
        $temporary = $overridePath . '.' . bin2hex(random_bytes(8)) . '.tmp';
        try {
            $json = json_encode(['useG1Credits' => $enabled], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
            if (file_put_contents($temporary, $json) === false || !chmod($temporary, 0600) || !rename($temporary, $overridePath)) {
                throw new RuntimeException("Failed to update {$overridePath}");
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }

        $path = $cliSettings ?? self::cliSettingsPath();
        $cli = self::readObject($path);

        if ($cli === null) {
            return;
        }

        $cli['useG1Credits'] = $enabled;

        if (file_put_contents($path, json_encode($cli, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n") === false) {
            throw new RuntimeException("Failed to update {$path}");
        }
    }

    private static function cliSettingsPath(): string
    {
        return Config::userHome() . '/.gemini/antigravity-cli/settings.json';
    }

    /**
     * A settings file's object, or null when there is no such file or it is not a JSON object —
     * "Unreadable settings leave credit overages disabled."
     *
     * @return array<string, mixed>|null
     */
    private static function readObject(string $path): ?array
    {
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        $parsed = json_decode((string) file_get_contents($path), true);

        return is_array($parsed) && ($parsed === [] || !array_is_list($parsed)) ? $parsed : null;
    }
}
