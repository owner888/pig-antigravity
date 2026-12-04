<?php

declare(strict_types=1);

namespace PigAntigravity\Test\Unit;

use PHPUnit\Framework\TestCase;
use PigAntigravity\AccountsPanel;

/**
 * The Antigravity accounts panel as blocks (`AccountsPanel`), and those blocks drawn by the page's
 * own `panels.js` under Node — what moved out of the page's `accounts.js` must still draw what it
 * drew: the accounts with their buttons, in both languages the page ships. The quota pools are
 * pig's Usage panel now.
 */
final class AntigravityPanelTest extends TestCase
{
    private const int NOW = 1_800_000_000_000;

    /** @return list<array{id: string, email: string, projectId: ?string, expires: ?int, active: bool}> */
    private static function rows(): array
    {
        return [
            ['id' => 'a1', 'email' => 'one@example.com', 'projectId' => 'p1', 'expires' => self::NOW + 30 * 60_000, 'active' => true],
            ['id' => 'a2', 'email' => '<two>@example.com', 'projectId' => null, 'expires' => self::NOW - 1, 'active' => false],
        ];
    }

    public function testTheAccountsPanelListsASignInThatIsOnlyInAuthJson(): void
    {
        // The page's server loads the extension once; a terminal signs in afterwards, writing
        // `auth.json` and no store. Opening the panel then lists that account.
        $dir = sys_get_temp_dir() . '/pig-ag-panel-' . bin2hex(random_bytes(4));
        mkdir($dir . '/project', 0o700, true);
        $auth = \Pig\CodingAgent\Auth::discover($dir . '/auth.json');

        try {
            [, $errors] = \Pig\CodingAgent\Extensions\ExtensionLoader::load($dir . '/project', cliPaths: [dirname(__DIR__, 2) . '/extensions/pig-antigravity.php'], home: $dir, auth: $auth);
            self::assertSame([], $errors);

            file_put_contents($dir . '/auth.json', json_encode(['antigravity' => ['type' => 'oauth', 'refresh' => 'r', 'access' => 'a', 'expires' => self::NOW, 'projectId' => 'p', 'email' => 'me@example.com', 'accountId' => 'me@example.com']]));

            $blocks = \Pig\CodingAgent\Web\WebPanels::answer('/api/panels/' . AccountsPanel::ID, ['method' => 'GET', 'body' => '', 'query' => ['locale' => 'en']])['body']['blocks'];
            $list = array_values(array_filter($blocks, static fn (array $b): bool => $b['type'] === 'list'))[0];

            self::assertSame(['me@example.com'], array_column($list['items'], 'title'));
            self::assertTrue($list['items'][0]['active']);
        } finally {
            \Pig\CodingAgent\Extensions\ExtensionApi::forgetWebPanels();
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function testPanelMigratesAnOldCurrentCredentialOnlyAfterAnExplicitAction(): void
    {
        $dir = sys_get_temp_dir() . '/pig-ag-panel-' . bin2hex(random_bytes(4));
        mkdir($dir . '/project', 0o700, true);
        $auth = \Pig\CodingAgent\Auth::discover($dir . '/auth.json');
        try {
            [, $errors] = \Pig\CodingAgent\Extensions\ExtensionLoader::load($dir . '/project', cliPaths: [dirname(__DIR__, 2) . '/extensions/pig-antigravity.php'], home: $dir, auth: $auth);
            self::assertSame([], $errors);
            $auth->setCredentials('antigravity', new \Pig\Ai\Utils\Oauth\OauthCredentials('old-refresh', 'old-access', PHP_INT_MAX, projectId: 'p', email: 'me@example.com'));
            $path = '/api/panels/' . AccountsPanel::ID;
            $get = static fn (): array => \Pig\CodingAgent\Web\WebPanels::answer($path, ['method' => 'GET', 'body' => '', 'query' => ['locale' => 'en']])['body']['blocks'];
            self::assertSame([], $get()[1]['items']);
            self::assertNull($auth->credentials('antigravity')?->accountId);
            $result = \Pig\CodingAgent\Web\WebPanels::answer($path, ['method' => 'POST', 'body' => '{"action":"migrate","locale":"en"}', 'query' => []]);
            self::assertTrue($result['body']['ok']);
            self::assertSame('me@example.com', $auth->credentials('antigravity')?->accountId);
            self::assertSame('old-access', $auth->credentials('antigravity')?->access);
            self::assertSame(['me@example.com'], array_column($get()[1]['items'], 'title'));
        } finally {
            \Pig\CodingAgent\Extensions\ExtensionApi::forgetWebPanels();
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function testPanelSelectionAndRemovalUseOnlyTheCoreStore(): void
    {
        $dir = sys_get_temp_dir() . '/pig-ag-panel-' . bin2hex(random_bytes(4));
        mkdir($dir . '/project', 0o700, true);
        $auth = \Pig\CodingAgent\Auth::discover($dir . '/auth.json');
        try {
            [, $errors] = \Pig\CodingAgent\Extensions\ExtensionLoader::load($dir . '/project', cliPaths: [dirname(__DIR__, 2) . '/extensions/pig-antigravity.php'], home: $dir, auth: $auth);
            self::assertSame([], $errors);
            $auth->setCredentials('antigravity', new \Pig\Ai\Utils\Oauth\OauthCredentials('one-refresh', 'one-access', PHP_INT_MAX, projectId: 'p1', email: 'one@example', accountId: 'one@example'));
            $legacy = json_encode(['version' => 1, 'activeAccountId' => 'two@example', 'accounts' => ['two@example' => ['refresh' => 'two-refresh', 'access' => 'two-access', 'expires' => PHP_INT_MAX, 'projectId' => 'p2', 'email' => 'two@example']]], JSON_THROW_ON_ERROR);
            file_put_contents($dir . '/antigravity-accounts.json', $legacy);
            $post = static fn (string $action, array $args = []): array => \Pig\CodingAgent\Web\WebPanels::answer('/api/panels/' . AccountsPanel::ID, ['method' => 'POST', 'body' => json_encode(['action' => $action, 'args' => $args, 'locale' => 'en'], JSON_THROW_ON_ERROR), 'query' => []])['body'];
            self::assertTrue($post('migrate')['ok']);
            self::assertSame('one-access', $auth->credentials('antigravity')?->access);
            $rows = $auth->listAccounts('antigravity');
            $other = array_values(array_filter($rows, static fn (array $row): bool => !$row['active']))[0];
            self::assertTrue($post('activate', ['id' => $other['id']])['ok']);
            self::assertSame('two-access', $auth->credentials('antigravity')?->access);
            self::assertTrue($post('remove', ['id' => $other['id']])['ok']);
            self::assertNull($auth->credentials('antigravity'));
            self::assertFalse($post('rotate')['ok'], 'the old implicit selection action is absent');
            self::assertSame($legacy, file_get_contents($dir . '/antigravity-accounts.json'));
        } finally {
            \Pig\CodingAgent\Extensions\ExtensionApi::forgetWebPanels();
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function testTheAccountsAreAListWithTheirButtons(): void
    {
        $blocks = AccountsPanel::blocks(self::rows(), ['bad entry skipped'], 'en', self::NOW);

        $this->assertSame('migrate', $blocks[0]['actions'][0]['action']);
        $this->assertStringContainsString('original file', $blocks[0]['actions'][0]['confirm']);
        [$active, $other] = $blocks[1]['items'];

        $this->assertTrue($active['active']);
        $this->assertSame('active', $active['detail']);
        $this->assertSame('token 30m left', $active['meta']);
        $this->assertSame(['remove'], array_column($active['actions'], 'action'), 'the active one cannot be made active');

        $this->assertSame('token expired', $other['meta']);
        $this->assertSame('error', $other['tone']);
        $this->assertSame(['activate', 'remove'], array_column($other['actions'], 'action'));
        $this->assertSame(['id' => 'a2'], $other['actions'][0]['args']);
        $this->assertSame('Forget <two>@example.com from pig? Any legacy backup is retained.', $other['actions'][1]['confirm']);

        $this->assertSame([['type' => 'text', 'text' => 'bad entry skipped', 'tone' => 'error']], array_slice($blocks, 2));
    }

    public function testMigrationActionIsAvailableWithoutAnyAccounts(): void
    {
        $one = AccountsPanel::blocks([self::rows()[0]], [], 'en', self::NOW);
        $this->assertSame('migrate', $one[0]['actions'][0]['action']);

        $none = AccountsPanel::blocks([], [], 'zh-CN', self::NOW);
        $this->assertSame(['type' => 'list', 'empty' => '暂无 Antigravity 账号。请在终端执行 /login antigravity。', 'items' => []], $none[1]);
        $this->assertSame('migrate', $none[0]['actions'][0]['action']);
    }

    public function testThePanelSpeaksThePagesLanguage(): void
    {
        $blocks = AccountsPanel::blocks(self::rows(), [], 'zh-CN', self::NOW);

        $this->assertSame('导入旧账号', $blocks[0]['actions'][0]['label']);
        $this->assertSame('使用中', $blocks[1]['items'][0]['detail']);
        $this->assertSame('令牌剩余 30 分钟', $blocks[1]['items'][0]['meta']);
        $this->assertSame('令牌剩余 2 小时', AccountsPanel::expiryLabel(self::NOW + 120 * 60_000, 'zh', self::NOW));
        $this->assertSame('token 2h left', AccountsPanel::expiryLabel(self::NOW + 120 * 60_000, 'fr', self::NOW), 'English for a language it lacks');
        $this->assertNull(AccountsPanel::expiryLabel(null, 'en', self::NOW));
    }

    public function testTheQuotaIsNotDrawnHere(): void
    {
        // It is pig's Usage panel, drawn from `QuotaClient::usageReport()` as every plan's is.
        $blocks = AccountsPanel::blocks(self::rows(), [], 'en', self::NOW);

        $this->assertSame(['actions', 'list'], array_column($blocks, 'type'));
    }

    public function testThePageDrawsWhatThePanelDescribes(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser code');
        }

        $fixture = [
            'accounts' => AccountsPanel::blocks(self::rows(), ['<b>bad</b>'], 'en', self::NOW),
        ];

        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' ' . escapeshellarg(\PigAntigravity\Test\PIG_DIR . '/packages/coding-agent/test/fixtures/web-panels.mjs')
            . ' ' . escapeshellarg((string) realpath(\PigAntigravity\Test\PIG_DIR . '/packages/coding-agent/src/Web/assets/js'))
            . ' ' . escapeshellarg(base64_encode(json_encode($fixture, JSON_THROW_ON_ERROR))) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertStringContainsString('Web panels: passed', implode("\n", $out));
    }
}
