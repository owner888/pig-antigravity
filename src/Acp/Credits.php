<?php

declare(strict_types=1);

namespace PigAntigravity\Acp;

use RuntimeException;
use stdClass;

/** Read and change only the official CLI's explicit credit preference. */
final class Credits
{
    public static function path(): string
    {
        $home = getenv('HOME') ?: getenv('USERPROFILE');
        if ($home === false) {
            throw new RuntimeException('Cannot find the official agy settings directory');
        }
        return $home . '/.gemini/antigravity-cli/settings.json';
    }

    public static function enabled(): bool
    {
        return (self::read(self::path())->useG1Credits ?? null) === true;
    }

    public static function set(bool $enabled): void
    {
        $path = self::path();
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the official agy settings directory');
        }
        $settings = self::read($path);
        $settings->useG1Credits = $enabled;
        $json = json_encode($settings, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $tmp = tempnam($directory, '.agy-credits-');
        if ($tmp === false) {
            throw new RuntimeException('Cannot stage the official agy settings');
        }
        try {
            if (file_put_contents($tmp, $json) !== strlen($json) || !rename($tmp, $path)) {
                throw new RuntimeException('Cannot write the official agy settings');
            }
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    private static function read(string $path): stdClass
    {
        if (!file_exists($path)) {
            return new stdClass();
        }
        $source = file_get_contents($path);
        $value = $source !== false ? json_decode($source, flags: JSON_THROW_ON_ERROR) : null;
        if (!$value instanceof stdClass) {
            throw new RuntimeException('Official agy settings must contain a JSON object');
        }
        return $value;
    }
}
