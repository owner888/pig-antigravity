<?php

declare(strict_types=1);

namespace PigAntigravity\Test\Unit;

use PHPUnit\Framework\TestCase;
use Pig\Ai\Extension\ProviderRegistry;
use Pig\Ai\Utils\Oauth\OauthCredentials;
use Pig\CodingAgent\Auth;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionCommandContext;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\ExtensionLoader;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Extensions\NoUi;
use Pig\CodingAgent\Test\Extensions\NoticingUi;
use Pig\CodingAgent\Web\ProviderAccountsPanel;
use Pig\CodingAgent\Web\WebPanels;

/** The provider has no private accounts UI; migration feeds the common core panel. */
final class AntigravityPanelTest extends TestCase
{
    public function testExplicitLegacyMigrationFeedsTheCoreAccountPanel(): void
    {
        $dir = sys_get_temp_dir() . '/pig-ag-panel-' . bin2hex(random_bytes(4));
        mkdir($dir . '/project', 0o700, true);
        $auth = Auth::discover($dir . '/auth.json');
        try {
            [$loaded, $errors] = ExtensionLoader::load($dir . '/project', cliPaths: [dirname(__DIR__, 2) . '/extensions/pig-antigravity.php'], home: $dir, auth: $auth);
            self::assertSame([], $errors);
            self::assertNull(ExtensionApi::webPanel('antigravity.accounts'));
            $auth->setCredentials('antigravity', new OauthCredentials('one-refresh', 'one-access', PHP_INT_MAX, projectId: 'p1', email: 'one@example'));
            $legacy = json_encode(['version' => 1, 'activeAccountId' => 'two@example', 'accounts' => ['two@example' => ['refresh' => 'two-refresh', 'access' => 'two-access', 'expires' => PHP_INT_MAX, 'projectId' => 'p2', 'email' => 'two@example']]], JSON_THROW_ON_ERROR);
            file_put_contents($dir . '/antigravity-accounts.json', $legacy);
            [$commands] = (new ExtensionRunner($loaded, $dir . '/project'))->commands();
            $ui = new NoticingUi();
            $handler = $commands['antigravity.accounts']->handler;
            $handler('migrate', new ExtensionContext($dir . '/project', ui: $ui, hasUi: true));
            self::assertStringContainsString('requires an idle user command', $ui->notices[0]);
            self::assertFileDoesNotExist($dir . '/auth.json.accounts.json');
            $ctx = new ExtensionCommandContext(static fn (): bool => true, ['cwd' => $dir . '/project', 'ui' => $ui, 'hasUi' => true], [], static fn () => null);
            $handler('migrate', $ctx);
            self::assertStringContainsString('Imported 1 legacy accounts', $ui->notices[1]);
            self::assertSame('one-access', $auth->credentials('antigravity')?->access);
            self::assertSame('one@example', $auth->credentials('antigravity')?->accountId);
            $panel = (new ProviderAccountsPanel($auth))->webPanel();
            $blocks = ($panel->render)(['locale' => 'en', 'section' => null]);
            self::assertCount(2, $blocks[1]['items']);
            $other = array_values(array_filter($blocks[1]['items'], static fn (array $row): bool => !$row['active']))[0];
            self::assertTrue(WebPanels::act($panel, $other['actions'][0], new NoUi())['ok']);
            self::assertSame('two-access', $auth->credentials('antigravity')?->access);
            self::assertTrue(WebPanels::act($panel, $other['actions'][1], new NoUi())['ok']);
            self::assertNull($auth->credentials('antigravity'));
            self::assertSame($legacy, file_get_contents($dir . '/antigravity-accounts.json'));
        } finally {
            ProviderRegistry::forget();
            ExtensionApi::forgetWebPanels();
            ExtensionApi::forgetUsageSources();
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }
}
