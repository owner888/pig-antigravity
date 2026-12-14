<?php

declare(strict_types=1);

namespace PigAntigravity\Test\Unit;

use LogicException;
use PHPUnit\Framework\TestCase;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Session\CustomEntry;
use Pig\CodingAgent\Session\JsonlSessionStore;
use Pig\CodingAgent\Session\SessionDeletion;
use PigAntigravity\Acp\ConversationDeletion;
use RuntimeException;

final class ConversationDeletionTest extends TestCase
{
    private const string OWNER = 'pig-owner';
    private const string FIRST = '00000000-0000-4000-8000-00000000000a';
    private const string SECOND = '00000000-0000-4000-8000-00000000000b';

    public function testDeletesOnlyOwnedIdsOnceAndAcceptsAnAlreadyDeletedConversation(): void
    {
        $entries = [
            self::entry(self::FIRST),
            self::entry(null), // Reset forgets resume, not ownership of previously linked ACP IDs.
            self::entry(self::SECOND),
            self::entry(strtoupper(self::SECOND)),
            self::entry('--older-than', 'fork-owner'),
            new CustomEntry('antigravity-acp-session', ['sessionId' => self::FIRST]),
        ];
        $commands = [];
        ConversationDeletion::delete(self::OWNER, $entries, __FILE__, static function (array $args) use (&$commands): array {
            $commands[] = $args;
            return $args[3] === self::FIRST
                ? [1, '', 'Error: conversation "' . self::FIRST . '" not found', false]
                : [0, '', '', false];
        });

        self::assertSame([
            ['conversations', 'clean', '--yes', self::FIRST],
            ['conversations', 'clean', '--yes', self::SECOND],
        ], $commands);
    }

    public function testOnlyLegacyOrForeignBindingsNeverStartTheCli(): void
    {
        $commands = [];
        ConversationDeletion::delete(self::OWNER, [
            new CustomEntry('antigravity-acp-session', ['sessionId' => self::FIRST, 'pigSessionId' => self::OWNER]),
            self::entry(self::SECOND, 'different-pig-session'),
            self::entry(null),
        ], __FILE__, static function (array $args) use (&$commands): array {
            $commands[] = $args;
            return [0, '', '', false];
        });
        self::assertSame([], $commands);
    }

    public function testAnOlderHostWithoutTheCanonicalFileDoesNotRunCleanup(): void
    {
        $calls = 0;
        ConversationDeletion::delete(self::OWNER, [self::entry(self::FIRST)], run: static function () use (&$calls): array {
            $calls++;
            return [0, '', '', false];
        });
        self::assertSame(0, $calls);
    }

    public function testAllIdsAreValidatedBeforeClearingAnything(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid saved Antigravity conversation ID');
        ConversationDeletion::delete(self::OWNER, [self::entry(self::FIRST), self::entry('--older-than')], __FILE__,
            static fn () => throw new LogicException('Validation must finish before launching the CLI'));
    }

    public function testARealLocalDeletionHookReportsFailureAndLeavesTheFileInPlace(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'pig-acp-delete-');
        $copy = tempnam(sys_get_temp_dir(), 'pig-acp-copy-');
        self::assertIsString($file);
        self::assertIsString($copy);
        file_put_contents($file, json_encode(['type' => 'session', 'id' => self::OWNER], JSON_THROW_ON_ERROR) . "\n"
            . json_encode(['type' => 'custom', 'customType' => ConversationDeletion::BINDING,
                'data' => ['pigSessionId' => self::OWNER, 'pigSessionFile' => $file, 'sessionId' => self::SECOND]], JSON_THROW_ON_ERROR) . "\n");
        copy($file, $copy);
        $api = new ExtensionApi();
        $api->registerSessionDeletionHandler(ConversationDeletion::BINDING,
            static fn (string $owner, array $entries, string $path) => ConversationDeletion::delete($owner, $entries, $path,
                static fn (): array => [1, '', 'Permission denied', false]));
        try {
            self::assertNull(SessionDeletion::before(new JsonlSessionStore(), $copy), 'Importing a byte-for-byte copy does not acquire deletion ownership');
            $problem = SessionDeletion::before(new JsonlSessionStore(), $file);
            self::assertIsString($problem);
            self::assertStringContainsString('local session retained', $problem);
            self::assertFileExists($file);
        } finally {
            ExtensionApi::forgetSessionDeletionHandlers();
            unlink($file);
            unlink($copy);
        }
    }

    private static function entry(?string $sessionId, string $owner = self::OWNER): CustomEntry
    {
        return new CustomEntry(ConversationDeletion::BINDING, ['pigSessionId' => $owner, 'pigSessionFile' => __FILE__, 'sessionId' => $sessionId]);
    }
}
