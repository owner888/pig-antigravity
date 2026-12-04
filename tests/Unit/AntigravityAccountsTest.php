<?php

declare(strict_types=1);

namespace PigAntigravity\Test\Unit;

use PHPUnit\Framework\TestCase;
use Pig\Ai\Utils\Oauth\OauthCredentials;
use Pig\CodingAgent\Auth;
use PigAntigravity\Accounts;
use PigAntigravity\AntigravityOauth;
use RuntimeException;

/** The retired mutable store is read only during an explicit migration. */
final class AntigravityAccountsTest extends TestCase
{
    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/pig-accounts-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o700, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testTheLegacyStoreCanBeImportedWithoutSelectingItsOldActiveAccount(): void
    {
        $this->write([
            'version' => 1,
            'activeAccountId' => 'second@example',
            'accounts' => [
                'first@example' => $this->account('first@example'),
                'second@example' => $this->account('second@example'),
            ],
        ]);
        $path = $this->directory . '/' . Accounts::FILE;
        $before = file_get_contents($path);
        $auth = new Auth($this->directory . '/auth.json');
        $auth->setCredentials('antigravity', new OauthCredentials('current-refresh', 'current-access', PHP_INT_MAX, projectId: 'project-first', email: 'First@Example'));
        self::assertSame(1, $auth->importLegacyAccounts('antigravity', Accounts::decodeForImport(...), AntigravityOauth::accountId(...)));
        self::assertSame('current-access', $auth->credentials('antigravity')?->access);
        self::assertSame('first@example', $auth->credentials('antigravity')?->accountId);
        self::assertCount(2, $auth->listAccounts('antigravity'));
        self::assertSame($before, file_get_contents($path));
        $auth->remove('antigravity');
        self::assertSame(0, $auth->importLegacyAccounts('antigravity', Accounts::decodeForImport(...)));
        self::assertSame([], $auth->listAccounts('antigravity'));
    }

    public function testLegacyImportDoesNotChooseAnAccountWhenTheCurrentFileIsEmpty(): void
    {
        $this->write(['version' => 1, 'activeAccountId' => 'first@example', 'accounts' => ['first@example' => $this->account('first@example')]]);
        $auth = new Auth($this->directory . '/auth.json');
        self::assertSame(1, $auth->importLegacyAccounts('antigravity', Accounts::decodeForImport(...)));
        self::assertNull($auth->credentials('antigravity'));
        self::assertSame([false], array_column($auth->listAccounts('antigravity'), 'active'));
    }

    public function testLegacyImportRefusesDuplicateIdentities(): void
    {
        $this->expectException(RuntimeException::class);
        Accounts::decodeForImport(json_encode([
            'version' => 1,
            'accounts' => ['a' => $this->account('First@Example'), 'b' => $this->account('first@example')],
        ], JSON_THROW_ON_ERROR));
    }

    public function testLegacyImportRefusesUnidentifiedAccounts(): void
    {
        $this->expectException(RuntimeException::class);
        Accounts::decodeForImport(json_encode(['version' => 1, 'accounts' => ['a' => $this->account('')]], JSON_THROW_ON_ERROR));
    }

    public function testLegacyImportRefusesUnknownVersion(): void
    {
        $this->expectException(RuntimeException::class);
        Accounts::decodeForImport('{"version":2,"accounts":{}}');
    }

    public function testLegacyImportRefusesMalformedCredentials(): void
    {
        $this->expectException(RuntimeException::class);
        Accounts::decodeForImport('{"version":1,"accounts":{"a":{"email":"one@example"}}}');
    }

    private function account(string $email): array
    {
        return [
            'refresh' => 'refresh-' . $email,
            'access' => 'access-' . $email,
            'expires' => 9_000_000_000_000,
            'projectId' => 'project-' . $email,
            'email' => $email,
            'accountId' => $email,
            'addedAt' => 1,
            'lastUsedAt' => 1,
        ];
    }

    private function write(array $store): void
    {
        file_put_contents($this->directory . '/' . Accounts::FILE, json_encode($store, JSON_THROW_ON_ERROR));
    }
}
