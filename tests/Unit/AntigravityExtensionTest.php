<?php

declare(strict_types=1);

namespace PigAntigravity\Test\Unit;

use PHPUnit\Framework\TestCase;
use Pig\Ai\Api;
use Pig\Ai\Extension\ProviderRegistry;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionLoader;
use Pig\CodingAgent\Packages\PackageManager;
use Pig\CodingAgent\Prompt\SlashCommands;
use Pig\CodingAgent\Settings;
use PigAntigravity\Acp\Cli;
use PigAntigravity\Acp\ConversationDeletion;
use PigAntigravity\Acp\Login;
use PigAntigravity\Acp\Provider;

final class AntigravityExtensionTest extends TestCase
{
    #[\Override]
    protected function tearDown(): void
    {
        ProviderRegistry::forget();
        ExtensionApi::forgetUsageSources();
        ExtensionApi::forgetSessionDeletionHandlers();
    }

    public function testThePackageLoadsHandoffAsARegularPromptTemplate(): void
    {
        $root = dirname(__DIR__, 2);
        $manager = new PackageManager($root, Settings::inMemory(['packages' => [$root]]), getenv('HOME'));
        [$templates, $warnings] = SlashCommands::fromResources(
            $manager->resolve(static fn (): string => 'skip')->enabledResources('prompts'),
        );

        self::assertSame([], $warnings);
        self::assertCount(1, $templates);
        self::assertSame('handoff', $templates[0]->name);
        self::assertSame('package', $templates[0]->sourceInfo['origin']);
        $prompt = SlashCommands::expand('/handoff', $templates);
        self::assertIsString($prompt);
        self::assertStringContainsString('`handoff.md`', $prompt);
        self::assertStringContainsString('switch models, or send the note elsewhere', $prompt);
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
        self::assertArrayHasKey(ConversationDeletion::BINDING, ExtensionApi::sessionDeletionHandlers());
        self::assertArrayNotHasKey('antigravity-acp-session', ExtensionApi::sessionDeletionHandlers());
        self::assertEqualsCanonicalizing(['google_search', 'generate_image', 'read_url_content'], array_map(static fn ($tool): string => $tool->name, $api->tools()));
    }
}
