<?php

declare(strict_types=1);

namespace PigAntigravity\Test\Unit;

use PHPUnit\Framework\TestCase;
use PigAntigravity\ImageGenerator;
use PigAntigravity\QuotaClient;
use Pig\Ai\Api;
use Pig\Ai\Extension\OauthFlow;
use Pig\Ai\Extension\ProviderRegistry;
use Pig\Ai\Extension\StreamApi;
use Pig\Ai\Models;
use Pig\Ai\Utils\Oauth\OauthError;
use Pig\CodingAgent\Auth;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionLoader;

final class AntigravityExtensionTest extends TestCase
{
    private string $home;

    #[\Override]
    protected function setUp(): void
    {
        // An empty home: the loader scans `~/.pig/agent/extensions` as well, and the machine this
        // runs on has a copy of this very extension installed there.
        $this->home = sys_get_temp_dir() . '/pig-ag-ext-' . bin2hex(random_bytes(4));
        mkdir($this->home, 0o700, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        ProviderRegistry::forget();
        ExtensionApi::forgetUsageSources();
        ExtensionApi::forgetWebPanels();
        rmdir($this->home);
    }

    /** @return array{0: list<\Pig\CodingAgent\Extensions\LoadedExtension>, 1: list<\Pig\CodingAgent\Extensions\ExtensionError>} */
    private function loadTheExtension(): array
    {
        $root = dirname(__DIR__, 2);

        return ExtensionLoader::load($this->home, cliPaths: [$root . '/extensions/pig-antigravity.php'], home: $this->home);
    }

    // ---- QuotaClient formatting ---------------------------------------------------------

    public function testProgressBarRendersCorrectFractions(): void
    {
        $this->assertSame('[' . str_repeat('-', 20) . ']', QuotaClient::progressBar(0.0));
        $this->assertSame('[' . str_repeat('█', 10) . str_repeat('-', 10) . ']', QuotaClient::progressBar(0.5));
        $this->assertSame('[' . str_repeat('█', 20) . ']', QuotaClient::progressBar(1.0));
        $this->assertSame('[' . str_repeat('█', 20) . ']', QuotaClient::progressBar(1.5)); // clamped
    }

    public function testFormatResetComputesRelativeCountdown(): void
    {
        $this->assertSame('n/a', QuotaClient::formatReset(null));
        $this->assertSame('n/a', QuotaClient::formatReset(''));

        $future = date('c', time() + 3600 * 2 + 60 * 15);
        $reset = QuotaClient::formatReset($future);
        $this->assertSame('2h 15m', $reset);

        $futureDays = date('c', time() + 86400 * 3 + 3600 * 4);
        $resetDays = QuotaClient::formatReset($futureDays);
        $this->assertSame('3d 4h', $resetDays);

        $past = date('c', time() - 100);
        $this->assertSame('now', QuotaClient::formatReset($past));
    }

    public function testFormatUsageSummaryRendersGroupsAndBuckets(): void
    {
        $usage = [
            'planLabel' => 'Google AI Pro (g1-pro-tier)',
            'groups' => [
                [
                    'displayName' => 'Gemini Quota',
                    'description' => 'Gemini 3 models',
                    'buckets' => [
                        [
                            'bucketId' => 'gemini-5h',
                            'displayName' => 'Gemini (5 hours)',
                            'window' => '5h',
                            'resetTime' => date('c', time() + 3600),
                            'description' => null,
                            'remainingFraction' => 0.85,
                        ],
                    ],
                ],
            ],
            'quotaError' => null,
        ];

        $summary = QuotaClient::formatUsageSummary($usage);

        $this->assertStringContainsString('Google AI Pro', $summary);
        $this->assertStringContainsString('Gemini Quota', $summary);
        $this->assertStringContainsString('85% left', $summary);
        $this->assertStringContainsString('Gemini (5 hours)', $summary);
    }

    /** This port's own, at the developer's request: the group's description, and colour by role. */
    public function testTheSummaryShowsEachGroupsDescriptionAndColoursABarByWhatIsLeft(): void
    {
        $bucket = static fn (string $name, float $left): array => ['bucketId' => $name, 'displayName' => $name, 'window' => null, 'resetTime' => null, 'description' => null, 'remainingFraction' => $left];
        $usage = [
            'planLabel' => 'Google AI Ultra (g1-ultra-tier)',
            'groups' => [
                ['displayName' => 'Gemini Models', 'description' => 'Models within this group: Gemini 4 Hydrogen, Gemini 3.8 Flash', 'buckets' => [$bucket('Weekly', 0.96), $bucket('Five Hour', 0.5)]],
                ['displayName' => 'Gemini 4 Argon', 'description' => '  ', 'buckets' => [$bucket('Argon Weekly', 0.38), $bucket('Argon Daily', 0.199)]],
            ],
            'quotaError' => null,
        ];

        $plain = explode("\n", QuotaClient::formatUsageSummary($usage));
        $this->assertSame('Gemini Models', $plain[2]);
        $this->assertSame('  Models within this group: Gemini 4 Hydrogen, Gemini 3.8 Flash', $plain[3]);
        $this->assertSame('  [' . str_repeat('█', 19) . '-] Weekly: 96% left · resets n/a', $plain[4]);
        $this->assertSame(['Gemini 4 Argon', '  [' . str_repeat('█', 8) . str_repeat('-', 12) . '] Argon Weekly: 38% left · resets n/a'], array_slice($plain, 7, 2), 'a blank description is no line');

        $painted = QuotaClient::formatUsageSummary($usage, static fn (string $role, string $text): string => "<{$role}>{$text}</{$role}>");
        $this->assertStringContainsString('<label>Google AI Ultra (g1-ultra-tier)</label>', $painted);
        $this->assertStringContainsString('<heading>Gemini Models</heading>', $painted);
        $this->assertStringContainsString('  <note>Models within this group: Gemini 4 Hydrogen, Gemini 3.8 Flash</note>', $painted);
        $this->assertStringContainsString('<plenty>[' . str_repeat('█', 19) . '-]</plenty> <label>Weekly: 96% left', $painted);
        $this->assertStringContainsString('<plenty>[' . str_repeat('█', 10), $painted, 'half left is still plenty');
        $this->assertStringContainsString('<low>[' . str_repeat('█', 8), $painted);
        $this->assertStringContainsString('<nearlyOut>[' . str_repeat('█', 4), $painted);
        $this->assertSame(preg_replace('/<[^>]+>/', '', $painted), implode("\n", $plain), 'the colours add nothing to the text');
    }

    public function testFormatModelsListRendersTable(): void
    {
        $usage = [
            'projectId' => 'my-project-123',
            'defaultAgentModelId' => 'gemini-3.8-flash',
            'models' => [
                [
                    'modelId' => 'gemini-3.8-flash',
                    'displayName' => 'Gemini 3.8 Flash',
                    'remainingFraction' => 0.75,
                    'resetTime' => date('c', time() + 1800),
                ],
                [
                    'modelId' => 'tab_completion_model',
                    'displayName' => 'Tab Model',
                    'remainingFraction' => 1.0,
                    'resetTime' => null,
                ],
            ],
        ];

        $list = QuotaClient::formatModelsList($usage, all: false);

        $this->assertStringContainsString('project=my-project-123', $list);
        $this->assertStringContainsString('gemini-3.8-flash', $list);
        $this->assertStringContainsString('75.0%', $list);
        // non-all skips tab_ models
        $this->assertStringNotContainsString('tab_completion_model', $list);
    }

    // ---- ImageGenerator validation & path resolution ------------------------------------

    public function testImageGeneratorResolvesSavePaths(): void
    {
        $cwd = '/Users/dev/project';

        // Default path inside .pig/generated-images/
        $defaultPath = ImageGenerator::resolveSavePath($cwd, null, 'image/png');
        $this->assertStringStartsWith('/Users/dev/project/.pig/generated-images/image-', $defaultPath);
        $this->assertStringEndsWith('.png', $defaultPath);

        // Custom filename
        $custom = ImageGenerator::resolveSavePath($cwd, 'output.jpg', 'image/jpeg');
        $this->assertSame('/Users/dev/project/output.jpg', $custom);

        // Custom directory
        $customDir = ImageGenerator::resolveSavePath($cwd, 'assets/', 'image/webp');
        $this->assertStringStartsWith('/Users/dev/project/assets/image-', $customDir);
        $this->assertStringEndsWith('.webp', $customDir);

        // pi-antigravity's `resolveImageSavePath()`: no extension is a directory; one of several
        // images written to a named file is numbered before the extension, not written over.
        $this->assertStringStartsWith('/Users/dev/project/shots/image-', ImageGenerator::resolveSavePath($cwd, 'shots', 'image/png'));
        $this->assertSame('/Users/dev/project/art/cat-2.png', ImageGenerator::resolveSavePath($cwd, './art/x/../cat.png', 'image/png', 1));
        $this->assertSame('/Users/dev/project/in.png', ImageGenerator::resolveSavePath($cwd, '/Users/dev/project/in.png', 'image/png'));

        // And nowhere but the working directory.
        foreach (['/etc/cron.d/x.png', '../other/x.png', 'a/../../x.png', '.', '/Users/dev/project-2/x.png'] as $outside) {
            try {
                ImageGenerator::resolveSavePath($cwd, $outside, 'image/png');
                $this->fail("{$outside} is outside the working directory");
            } catch (\RuntimeException $error) {
                $this->assertSame('Image save path must be inside the working directory.', $error->getMessage());
            }
        }
    }

    // ---- Antigravity extension loading & capabilities -----------------------------------

    public function testAntigravityExtensionLoadsCommandsAndTool(): void
    {
        $root = dirname(__DIR__, 2);
        [$loaded, $errors] = $this->loadTheExtension();

        $this->assertSame([], $errors);
        $this->assertNotEmpty($loaded);

        $ext = null;
        foreach ($loaded as $candidate) {
            if ($candidate->name === 'pig-antigravity' || $candidate->name === 'antigravity') {
                $ext = $candidate;
                break;
            }
        }

        $this->assertNotNull($ext);

        // Check tool registration: google_search, read_url_content and generate_image are registered by default
        $tools = $ext->api->tools();
        $this->assertCount(3, $tools);
        $toolNames = array_map(static fn ($t): string => $t->name, $tools);
        $this->assertContains('google_search', $toolNames);
        $this->assertContains('generate_image', $toolNames);
        $this->assertContains('read_url_content', $toolNames);

        $fetchTool = $tools[array_search('read_url_content', $toolNames, true)];
        $this->assertSame(['url'], array_keys($fetchTool->parameters['properties']));
        $this->assertSame(['url'], $fetchTool->parameters['required']);
        $this->assertStringContainsString('no JavaScript execution', $fetchTool->description);
        $this->assertNotSame([], preg_grep('/local file/', $fetchTool->promptGuidelines));

        $imageTool = $tools[array_search('generate_image', $toolNames, true)];
        $this->assertSame('generate_image', $imageTool->name);
        $this->assertSame('Generate image', $imageTool->label);
        $this->assertArrayHasKey('prompt', $imageTool->parameters['properties']);
        $this->assertArrayHasKey('aspectRatio', $imageTool->parameters['properties']);
        $this->assertSame('array', $imageTool->parameters['properties']['referenceImages']['type']);
        $this->assertContains('prompt', $imageTool->parameters['required']);

        $searchTool = $tools[array_search('google_search', $toolNames, true)];
        $this->assertSame('google_search', $searchTool->name);
        $this->assertSame('Google Search', $searchTool->label);
        $this->assertArrayHasKey('query', $searchTool->parameters['properties']);
        $this->assertContains('query', $searchTool->parameters['required']);

        // Check commands registered into hookApi
        $commands = [];
        $hookRunner = new \Pig\CodingAgent\Extensions\ExtensionRunner([new \Pig\CodingAgent\Extensions\LoadedExtension($ext->path, $ext->resolved, $ext->name, $ext->api)], $root);
        [$registeredCommands] = $hookRunner->commands();

        $this->assertArrayHasKey('antigravity.usage', $registeredCommands);
        $this->assertArrayHasKey('antigravity.models', $registeredCommands);
        $this->assertArrayHasKey('antigravity.accounts', $registeredCommands);
        $this->assertArrayHasKey('antigravity.doctor', $registeredCommands);
        $this->assertArrayHasKey('antigravity.refresh', $registeredCommands);
        $this->assertArrayHasKey('antigravity.image', $registeredCommands);
        $this->assertArrayHasKey('antigravity.search', $registeredCommands);
        $this->assertArrayHasKey('antigravity.credits', $registeredCommands);
        $this->assertArrayHasKey('antigravity.fetch', $registeredCommands);
    }

    public function testTheFetchToolIsLeftOutWhenTheEnvironmentSaysSo(): void
    {
        foreach (['ANTIGRAVITY_NO_FETCH_TOOL' => ['google_search', 'generate_image'], 'ANTIGRAVITY_NO_EXTRA_TOOLS' => []] as $variable => $left) {
            putenv("{$variable}=1");

            try {
                [$loaded] = $this->loadTheExtension();
                $names = array_map(static fn ($tool): string => $tool->name, $loaded[0]->api->tools());
                sort($names);
                sort($left);
                $this->assertSame($left, $names, $variable);
            } finally {
                putenv($variable);
                \Pig\Ai\Extension\ProviderRegistry::forget();
                \Pig\CodingAgent\Extensions\ExtensionApi::forgetUsageSources();
                \Pig\CodingAgent\Extensions\ExtensionApi::forgetWebPanels();
            }
        }
    }

    public function testTheFetchCommandRefusesAnUnsafeAddressAndSaysHowItIsUsed(): void
    {
        putenv("PIG_CODING_AGENT_DIR={$this->home}");
        putenv("PI_HOME={$this->home}");

        try {
            [$loaded] = $this->loadTheExtension();
            $ext = $loaded[0];
            [$commands] = (new \Pig\CodingAgent\Extensions\ExtensionRunner([new \Pig\CodingAgent\Extensions\LoadedExtension($ext->path, $ext->resolved, $ext->name, $ext->api)], $this->home))->commands();
            $ui = new \Pig\CodingAgent\Test\Extensions\NoticingUi();
            $ctx = new \Pig\CodingAgent\Extensions\ExtensionContext('.', ui: $ui, hasUi: true);

            ($commands['antigravity.fetch']->handler)('  ', $ctx);
            ($commands['antigravity.fetch']->handler)('--raw http://localhost/admin', $ctx);
            ($commands['antigravity.fetch']->handler)('https://example.com/page', $ctx);

            $this->assertSame([
                '[warning] Usage: /antigravity.fetch [--raw] [--path <file>] <url>',
                '[warning] That URL is a private or local address, which the fetch service cannot reach.',
                '[warning] No Antigravity credentials. Run /login antigravity first.',
            ], $ui->notices);
        } finally {
            putenv('PIG_CODING_AGENT_DIR');
            putenv('PI_HOME');
        }
    }

    public function testTheCreditsCommandTurnsOveragesOnAndOffAndSaysWhereTheyStand(): void
    {
        putenv("PIG_CODING_AGENT_DIR={$this->home}");
        putenv("PI_HOME={$this->home}");

        try {
            [$loaded] = $this->loadTheExtension();
            $ext = $loaded[0];
            [$commands] = (new \Pig\CodingAgent\Extensions\ExtensionRunner([new \Pig\CodingAgent\Extensions\LoadedExtension($ext->path, $ext->resolved, $ext->name, $ext->api)], $this->home))->commands();
            $ui = new \Pig\CodingAgent\Test\Extensions\NoticingUi();
            $ctx = new \Pig\CodingAgent\Extensions\ExtensionContext('.', ui: $ui, hasUi: true);

            // Not signed in: no balance to ask for, and overages off until turned on.
            ($commands['antigravity.credits']->handler)('', $ctx);
            $this->assertSame("[info] Remaining AI Credits: 0 (or not reported by subscription)\nAI Credit Overages: DISABLED\n\nUsage:\n  /antigravity.credits on   - Enable AI credits overage on quota exhaustion\n  /antigravity.credits off  - Disable AI credits overage", $ui->notices[0]);

            ($commands['antigravity.credits']->handler)(' ON ', $ctx);
            $this->assertSame('[warning] Change credit overages from an explicit user command while idle.', $ui->notices[1]);
            $this->assertFileDoesNotExist("{$this->home}/antigravity-credits.json");
            $commandCtx = new \Pig\CodingAgent\Extensions\ExtensionCommandContext(
                static fn (): bool => true, ['cwd' => '.', 'ui' => $ui, 'hasUi' => true], [], static fn () => throw new \LogicException('No replacement'),
            );
            ($commands['antigravity.credits']->handler)(' ON ', $commandCtx);
            $this->assertSame("[info] Antigravity AI credit overages: ENABLED.\nRequests will supply enabledCreditTypes: ['GOOGLE_ONE_AI'] to use credit balance when standard quota is exhausted.", $ui->notices[2]);
            $this->assertTrue(json_decode((string) file_get_contents("{$this->home}/antigravity-credits.json"), true)['useG1Credits']);
            $this->assertFileDoesNotExist("{$this->home}/settings.json");
            $this->assertTrue(\PigAntigravity\Credits::enabled());

            ($commands['antigravity.doctor']->handler)('', $ctx);
            $this->assertStringContainsString("\naiCreditOverages=enabled\nrouting=consumer\n", $ui->notices[3]);

            ($commands['antigravity.credits']->handler)('off', $commandCtx);
            $this->assertSame("[info] Antigravity AI credit overages: DISABLED.\nRequests will not tap into AI credits.", $ui->notices[4]);
            $this->assertFalse(\PigAntigravity\Credits::enabled());
        } finally {
            putenv('PIG_CODING_AGENT_DIR');
            putenv('PI_HOME');
            foreach (['settings.json', 'antigravity-credits.json'] as $file) {
                if (is_file("{$this->home}/{$file}")) {
                    unlink("{$this->home}/{$file}");
                }
            }
        }
    }

    public function testRefreshingTheCatalogWithoutAnAccountSaysToSignInFirst(): void
    {
        // pi-antigravity's `/antigravity.refresh`: no key, no request, and its words. Both homes,
        // or `Auth` reads the real `~/.pi/agent/auth.json` and the refresh goes out for real.
        putenv("PIG_CODING_AGENT_DIR={$this->home}");
        putenv("PI_HOME={$this->home}");

        try {
            [$loaded] = $this->loadTheExtension();
            $ext = $loaded[0];
            [$commands] = (new \Pig\CodingAgent\Extensions\ExtensionRunner([new \Pig\CodingAgent\Extensions\LoadedExtension($ext->path, $ext->resolved, $ext->name, $ext->api)], $this->home))->commands();
            $ui = new \Pig\CodingAgent\Test\Extensions\NoticingUi();

            ($commands['antigravity.refresh']->handler)('', new \Pig\CodingAgent\Extensions\ExtensionContext('.', ui: $ui, hasUi: true));

            $this->assertSame(['[warning] No Antigravity credentials. Run /login antigravity first.'], $ui->notices);
        } finally {
            putenv('PIG_CODING_AGENT_DIR');
            putenv('PI_HOME');
        }
    }

    // ---- what loading the extension puts into the core ----------------------------------

    public function testLoadingTheExtensionRegistersTheProviderAndUnloadingTakesItBack(): void
    {
        // The whole of the move: nothing about this provider is in `packages/` any more, so
        // `--model antigravity/...`, `/login antigravity` and `Stream` only know the name once
        // the extension has loaded — and forget it when the registry is cleared.
        $this->assertNull(Models::find('antigravity', 'gemini-3.8-flash'), 'not before the extension loads');
        $this->assertNull(Auth::signIn('antigravity'));
        $this->assertFalse(Models::isResold('antigravity'));

        [$loaded, $errors] = $this->loadTheExtension();
        $this->assertSame([], $errors);

        $model = Models::find('antigravity', 'gemini-3.8-flash');
        $this->assertNotNull($model);
        $this->assertSame(Api::Extension, $model->api);
        $this->assertInstanceOf(StreamApi::class, ProviderRegistry::apiFor($model));
        // The image models, behind the provider's own image generation.
        $image = Models::findOfType(\Pig\Ai\ModelType::Image, 'antigravity', ImageGenerator::DEFAULT_MODEL);
        $this->assertInstanceOf(\Pig\Ai\ImageModel::class, $image);
        $this->assertSame(\Pig\Ai\ImageApi::Extension, $image->api);
        $this->assertInstanceOf(ImageGenerator::class, ProviderRegistry::imageApiFor($image));
        $this->assertInstanceOf(OauthFlow::class, Auth::signIn('antigravity'));
        $this->assertSame('Antigravity (Gemini 3, Claude, GPT-OSS)', Auth::signIn('antigravity')?->label());
        // Resold: `claude-sonnet-4-6` bare is still Anthropic's.
        $this->assertTrue(Models::isResold('antigravity'));
        $this->assertNotSame('antigravity', Models::get('claude-sonnet-4-6')?->provider);
        // The host's shared accounts panel is registered by HttpServer, not by this provider.
        $this->assertTrue(ProviderRegistry::get('antigravity')->managedAccounts);
        $this->assertNull(ExtensionApi::webPanel('antigravity.accounts'));
        ProviderRegistry::forget();
        ExtensionApi::forgetUsageSources();
        ExtensionApi::forgetWebPanels();

        $this->assertNull(Models::find('antigravity', 'gemini-3.8-flash'));
        $this->assertNull(Models::findOfType(\Pig\Ai\ModelType::Image, 'antigravity', ImageGenerator::DEFAULT_MODEL));
        $this->assertNull(Auth::signIn('antigravity'));
    }

    public function testTheExtensionLoadsWithHalfAClientPairAndRefusesOnlyAtSignIn(): void
    {
        // The sign-in row has to be there to say what is wrong; refusing at load would make the
        // provider silently absent, which reads as the list being broken.
        putenv('ANTIGRAVITY_CLIENT_ID=only-the-id');
        putenv('ANTIGRAVITY_CLIENT_SECRET');

        $problem = null;

        try {
            [, $errors] = $this->loadTheExtension();
            $this->assertSame([], $errors);

            $flow = Auth::signIn('antigravity');
            $this->assertInstanceOf(OauthFlow::class, $flow);

            $flow->login(static function (): void {
            }, static fn (): ?string => null);
        } catch (OauthError $caught) {
            $problem = $caught;
        } finally {
            putenv('ANTIGRAVITY_CLIENT_ID');
        }

        $this->assertNotNull($problem);
        $this->assertStringContainsString('only the id is set', $problem->getMessage());
    }
}
