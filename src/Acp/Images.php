<?php

declare(strict_types=1);

namespace PigAntigravity\Acp;

use Closure;
use Pig\Ai\Timestamp;
use Pig\Async\AbortSignal;
use RuntimeException;

/** Image generation through agy's native image-generator subagent, never through HTTP. */
final readonly class Images
{
    public const array RATIOS = ['1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4', '9:16', '16:9', '21:9'];
    private const int MAX_IMAGE_BYTES = 20 * 1024 * 1024;

    public function __construct(private Tasks $tasks)
    {
    }

    public function generate(
        string $prompt,
        string $cwd,
        ?string $ratio = null,
        ?string $path = null,
        array $referenceImages = [],
        ?AbortSignal $signal = null,
        ?Closure $status = null,
    ): array {
        if (trim($prompt) === '') {
            throw new RuntimeException('Image prompt is required.');
        }
        if ($ratio !== null && !in_array($ratio, self::RATIOS, true)) {
            throw new RuntimeException('Unsupported image aspect ratio.');
        }
        if (count($referenceImages) > 4) {
            throw new RuntimeException('At most 4 reference images are allowed.');
        }
        $root = realpath($cwd);
        if ($root === false) {
            throw new RuntimeException('The image workspace does not exist.');
        }
        $file = 'antigravity-' . Timestamp::nowMs() . '.png';
        $target = self::projectPath($root, $path ?? '.pig/generated-images/' . $file);
        if (is_dir($target) || pathinfo($target, PATHINFO_EXTENSION) === '') {
            $target .= DIRECTORY_SEPARATOR . $file;
        }
        $refs = [];
        foreach ($referenceImages as $ref) {
            $local = self::projectPath($root, $ref);
            if (!is_file($local)) {
                throw new RuntimeException('Reference image does not exist inside the project.');
            }
            $refs[] = $local;
        }
        $brief = "Use your `image-generator` subagent to generate the requested image.\n"
            . "Do not run shell commands or modify project source files.\n"
            . "Reply with the exact absolute path of the generated image file.\n\nPrompt: " . trim($prompt);
        if ($ratio !== null) {
            $brief .= "\nAspect ratio: {$ratio}";
        }
        if ($refs !== []) {
            $brief .= "\nReference image files to use: " . implode(', ', $refs);
        }
        $started = time();
        $result = $this->tasks->run(
            $brief, $root, $refs === [] ? ['invoke_subagent', 'generate_image', 'send_message'] : ['invoke_subagent', 'generate_image', 'send_message', 'read_file'],
            signal: $signal, status: $status, referenceFiles: $refs,
        );
        $home = getenv('HOME') ?: getenv('USERPROFILE');
        $roots = [$root];
        if ($home !== false) {
            foreach (['/.gemini/antigravity/brain', '/.gemini/antigravity-cli'] as $dir) {
                $artifactRoot = realpath($home . $dir);
                if ($artifactRoot !== false) {
                    $roots[] = $artifactRoot;
                }
            }
        }
        $candidates = [$target];
        foreach ([$result['text'], ...$result['outputs']] as $text) {
            preg_match_all('~(?:file://)?((?:[A-Za-z]:)?[/\\\\\\\\][^\r\n"\'`<>()[\]]+?\.(?:png|jpe?g|webp|gif))(?=[\s"\'`<>)\],}]|$)~i', $text, $found);
            array_push($candidates, ...$found[1]);
        }
        foreach (array_unique($candidates) as $candidate) {
            $source = realpath($candidate);
            if ($source === false || !is_file($source)
                || array_filter($roots, static fn (string $dir): bool => str_starts_with($source, rtrim($dir, '/\\') . DIRECTORY_SEPARATOR)) === []
                || filemtime($source) < $started || filesize($source) > self::MAX_IMAGE_BYTES) {
                continue;
            }
            $data = file_get_contents($source, length: self::MAX_IMAGE_BYTES + 1);
            if ($data === false || strlen($data) > self::MAX_IMAGE_BYTES || ($mime = self::mime($data)) === null) {
                continue;
            }
            if ($source !== $target) {
                $parent = dirname($target);
                if (!is_dir($parent) && !mkdir($parent, 0o700, true) && !is_dir($parent)) {
                    throw new RuntimeException('Could not create the generated images directory.');
                }
                self::projectPath($root, substr($target, strlen($root) + 1));
                $tmp = tempnam($parent, '.agy-image-');
                if ($tmp === false) {
                    throw new RuntimeException('Could not stage the generated image.');
                }
                try {
                    if (file_put_contents($tmp, $data) !== strlen($data) || !rename($tmp, $target)) {
                        throw new RuntimeException('Could not save the generated image.');
                    }
                } finally {
                    if (is_file($tmp)) {
                        unlink($tmp);
                    }
                }
            }

            return ['savedPath' => $target, 'mimeType' => $mime, 'data' => base64_encode($data), 'summary' => $result['text']];
        }

        throw new RuntimeException('Antigravity ACP did not produce a new readable image in the project or its artifact directory.');
    }

    private static function projectPath(string $root, string $relative): string
    {
        if (str_contains($relative, "\0") || preg_match('~^(?:[/\\\\\\\\]|[A-Za-z]:)~', $relative) === 1) {
            throw new RuntimeException('Image path must be project-relative.');
        }
        $path = $root;
        foreach (preg_split('~[/\\\\\\\\]~', $relative) ?: [] as $part) {
            if ($part === '..') {
                throw new RuntimeException('Image path must stay inside the project.');
            }
            if ($part !== '' && $part !== '.') {
                $path .= DIRECTORY_SEPARATOR . $part;
                if (is_link($path)) {
                    throw new RuntimeException('Image path may not traverse a symbolic link.');
                }
            }
        }
        if ($path === $root) {
            throw new RuntimeException('An image file or subdirectory is required.');
        }
        return $path;
    }

    private static function mime(string $data): ?string
    {
        return match (true) {
            str_starts_with($data, "\x89PNG\r\n\x1a\n") => 'image/png',
            str_starts_with($data, "\xff\xd8\xff") => 'image/jpeg',
            str_starts_with($data, 'RIFF') && substr($data, 8, 4) === 'WEBP' => 'image/webp',
            str_starts_with($data, 'GIF87a'), str_starts_with($data, 'GIF89a') => 'image/gif',
            default => null,
        };
    }
}
