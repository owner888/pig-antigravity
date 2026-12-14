<?php

declare(strict_types=1);

namespace PigAntigravity\Acp;

use Closure;
use Pig\CodingAgent\Session\CustomEntry;
use Pig\Tui\Process;
use RuntimeException;

/** Remove only official ACP conversations explicitly owned by the confirmed pig session. */
final class ConversationDeletion
{
    public const string BINDING = 'antigravity-owned-acp-session';

    /** pig's import can copy the session ID along with the JSONL, so the ID alone is not ownership. */
    public static function owns(array $data, string $pigSessionId, ?string $pigSessionFile): bool
    {
        $recorded = $data['pigSessionFile'] ?? null;
        return $pigSessionFile !== null
            && ($data['pigSessionId'] ?? null) === $pigSessionId
            && is_string($recorded) && !str_contains($recorded, "\0") && realpath($recorded) === $pigSessionFile;
    }

    /**
     * @param list<CustomEntry> $entries
     * @param string|null $pigSessionFile canonical JSONL path, absent on earlier pig versions
     * @param (Closure(list<string>): array{int, string, string, bool})|null $run fixture runner
     */
    public static function delete(string $pigSessionId, array $entries, ?string $pigSessionFile = null, ?Closure $run = null): void
    {
        $ids = [];
        foreach ($entries as $entry) {
            $data = $entry->data;
            if ($entry->customType !== self::BINDING || !is_array($data) || !self::owns($data, $pigSessionId, $pigSessionFile)
                || !isset($data['sessionId'])) {
                continue;
            }
            $id = $data['sessionId'];
            // Never give a prefix, option, or an empty ID list to the official clean command.
            if (!is_string($id) || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $id) !== 1) {
                throw new RuntimeException('Invalid saved Antigravity conversation ID; local session retained');
            }
            $ids[strtolower($id)] ??= $id;
        }

        $run ??= static fn (array $args): array => Process::runAsync([Cli::binary(), ...$args], 20.0, maxBuffer: 1024 * 1024);
        foreach ($ids as $id) {
            [$exit, $stdout, $stderr, $truncated] = $run(['conversations', 'clean', '--yes', $id]);
            if (!$truncated && ($exit === 0 || ($exit === 1 && trim($stdout . "\n" . $stderr) === 'Error: conversation "' . $id . '" not found'))) {
                continue;
            }
            throw new RuntimeException('Official Antigravity conversation deletion failed (exit ' . $exit . '); local session retained');
        }
    }
}
