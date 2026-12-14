<?php

declare(strict_types=1);

namespace PigAntigravity\Test\Unit;

use PHPUnit\Framework\TestCase;
use Pig\Ai\Api;
use Pig\Ai\Extension\ProviderRegistry;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionLoader;
use PigAntigravity\Acp\Cli;
use PigAntigravity\Acp\Login;
use PigAntigravity\Acp\Provider;

final class AntigravityExtensionTest extends TestCase
{
    #[\Override]
    protected function tearDown(): void
    {
        ProviderRegistry::forget();
        ExtensionApi::forgetUsageSources();
    }

    public function testExtensionRegistersOnlyTheOfficialAcpPathAndNewCommands(): void
    {
        $cwd = dirname(__DIR__, 2);
        [$loaded, $errors] = ExtensionLoader::load($cwd, cliPaths: [$cwd . '/extensions/pig-antigravity.php'], home: getenv('HOME'));

        self::assertSame([], $errors);
        self::assertCount(1, $loaded);
        $api = $loaded[0]->api;
        $provider = ProviderRegistry::get('antigravity');
        self::assertInstanceOf(Provider::class, $provider?->api);
        self::assertInstanceOf(Login::class, $provider->oauth);
        self::assertFalse($provider->managedAccounts);
        self::assertSame([], $provider->images);
        self::assertSame(Api::Extension, $provider->models[0]->api);
        self::assertSame(Cli::BASE_URL, $provider->models[0]->baseUrl);
        self::assertArrayHasKey('antigravity.acp', $api->commands());
        self::assertArrayNotHasKey('antigravity.accounts', $api->commands());
        self::assertEqualsCanonicalizing(['google_search', 'generate_image', 'read_url_content'], array_map(static fn ($tool): string => $tool->name, $api->tools()));
    }
}
