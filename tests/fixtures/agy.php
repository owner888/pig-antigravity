<?php

declare(strict_types=1);

// Synthetic official CLI. Never imports auth, opens the network, or starts another process.
$args = array_slice($argv, 1);
$fixtureId = '00000000-0000-4000-8000-00000000ac01';
if ($args === ['conversations', 'clean', '--yes', $fixtureId]) {
    $log = getenv('ANTIGRAVITY_FIXTURE_CLEAN_LOG');
    exit(is_string($log) && file_put_contents($log, $fixtureId . "\n", FILE_APPEND) !== false ? 0 : 2);
}
if ($args === ['models']) {
    echo "gemini-4-neon-low\tGemini 4 Neon (Low)\ngemini-4-neon-high\tGemini 4 Neon (High)\n";
    exit(0);
}
if ($args === ['usage']) {
    echo "Gemini\t5-hour limit\t75%\t2099-01-01T00:00:00Z\n";
    exit(0);
}
if ($args === ['acp', '--login']) {
    exit(0);
}
if (array_slice($args, 0, 2) !== ['acp', '--stdio']) {
    exit(2);
}

$send = static fn (array $message) => fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', ...$message], JSON_THROW_ON_ERROR) . "\n");
$update = static fn (string $session, array $update) => $send(['method' => 'session/update', 'params' => ['sessionId' => $session, 'update' => $update]]);
$chunk = static fn (string $session, string $text, string $kind = 'agent_message_chunk') => $update($session, [
    'sessionUpdate' => $kind, 'content' => ['type' => 'text', 'text' => $text],
]);
$id = $fixtureId;
$servers = [];
$mode = 'default';
$config = static fn (string $mode): array => [
    ['id' => 'mode', 'currentValue' => $mode, 'options' => [['value' => 'default'], ['value' => 'plan']]],
    ['id' => 'model', 'currentValue' => 'gemini-4-neon', 'options' => [['value' => 'gemini-4-neon']]],
    ['id' => 'thought_level', 'currentValue' => 'low', 'options' => [['value' => 'low'], ['value' => 'high']]],
];
$thought = 'low';
$count = 0;
$loaded = false;
$awaiting = null;
while (($line = fgets(STDIN)) !== false) {
    $request = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    $params = $request['params'] ?? [];
    $method = $request['method'] ?? null;
    if ($method === null && ($request['id'] ?? null) === 'fixture-permission' && $awaiting !== null) {
        $outcome = $request['result']['outcome']['outcome'];
        $update($id, [
            'sessionUpdate' => 'tool_call_update', 'toolCallId' => 'fixture-native-permission',
            'status' => $outcome === 'selected' ? 'completed' : 'failed',
        ]);
        $chunk($id, $outcome);
        $send(['id' => $awaiting, 'result' => ['stopReason' => 'end_turn']]);
        $awaiting = null;
        continue;
    }
    if ($method === 'session/cancel') {
        if ($awaiting !== null) {
            $send(['id' => $awaiting, 'result' => ['stopReason' => 'cancelled']]);
            $awaiting = null;
        }
        continue;
    }
    $reply = (object) [];
    if ($method === 'initialize') {
        $reply = ['protocolVersion' => 1, 'agentInfo' => ['name' => 'fixture', 'version' => '99.0']];
    } elseif ($method === 'session/new' || $method === 'session/load') {
        if ($method === 'session/load' && $params['sessionId'] === 'fixture-unavailable') {
            $send(['id' => $request['id'], 'error' => ['code' => -32004, 'message' => 'Saved conversation not found']]);
            continue;
        }
        $servers = $params['mcpServers'];
        $loaded = $method === 'session/load';
        if ($loaded) {
            $id = $params['sessionId'];
            $update($id, ['sessionUpdate' => 'usage_update', 'used' => 48000, 'size' => 1000000]);
        } else {
            $update($id, ['sessionUpdate' => 'usage_update', 'used' => 0, 'size' => 1000000]);
        }
        $update($id, ['sessionUpdate' => 'available_commands_update', 'availableCommands' => [['name' => 'plan', 'description' => 'plan first']]]);
        $reply = ['sessionId' => $id, 'configOptions' => $config($mode), '_meta' => ['antigravity' => ['tier' => ['name' => 'Fixture']]]];
    } elseif ($method === 'session/set_config_option') {
        if ($params['configId'] === 'mode') {
            $mode = $params['value'];
        } elseif ($params['configId'] === 'thought_level') {
            $thought = $params['value'];
        }
    } elseif ($method === 'session/prompt') {
        $count++;
        if (!$loaded) {
            $update($id, ['sessionUpdate' => 'usage_update', 'used' => 32000, 'size' => 1000000]);
        }
        $update('unrelated-fixture-session', ['sessionUpdate' => 'usage_update', 'used' => 17, 'size' => 20]);
        $update($id, ['sessionUpdate' => 'usage_update', 'used' => 17, 'size' => 0]);
        $text = implode("\n", array_column($params['prompt'], 'text'));
        if ($text === 'hold prompt') {
            $awaiting = $request['id'];
            $update($id, ['sessionUpdate' => 'tool_call', 'toolCallId' => 'waiting', 'title' => 'Wait for data', 'status' => 'in_progress']);
            $chunk($id, 'waiting for cancellation');
            continue;
        }
        if (str_contains($text, 'permission') || str_contains($text, 'search_web')) {
            $awaiting = $request['id'];
            $name = str_contains($text, 'search_web') && !str_contains($text, 'denied query') ? 'search_web' : 'shell';
            $send(['method' => 'session/request_permission', 'id' => 'fixture-permission', 'params' => [
                'sessionId' => $id, 'toolCall' => [
                    'toolCallId' => 'fixture-native-permission', 'name' => $name, 'title' => $name,
                    'rawInput' => ['private' => 'fixture payload not for display'],
                ],
                'options' => [['kind' => 'allow_once', 'name' => 'Allow once', 'optionId' => 'allow']],
            ]]);
            continue;
        }
        $chunk($id, 'thinking first', 'agent_thought_chunk');
        if (str_contains($text, 'use the tool')) {
            $update($id, [
                'sessionUpdate' => 'tool_call', 'toolCallId' => 'native-search', 'title' => 'Search documentation',
                'status' => 'pending', 'rawInput' => ['query' => 'fixture payload not for display'],
            ]);
            $update($id, ['sessionUpdate' => 'tool_call_update', 'toolCallId' => 'native-search', 'status' => 'in_progress']);
            $update($id, [
                'sessionUpdate' => 'tool_call', 'toolCallId' => 'host-echo', 'title' => 'Run mcp_pig_fixture_tool', 'status' => 'pending',
            ]);
            $send(['method' => 'session/request_permission', 'id' => 'fixture-mcp', 'params' => [
                'sessionId' => $id,
                'toolCall' => ['kind' => 'other', 'title' => 'Run mcp_pig_fixture_tool', 'rawInput' => ['text' => 'echoed']],
                'options' => [['kind' => 'allow_once', 'name' => 'Allow once', 'optionId' => 'allow']],
            ]]);
            $permission = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
            if (($permission['result']['outcome']['optionId'] ?? null) !== 'allow') {
                $send(['id' => $request['id'], 'error' => ['code' => -32000, 'message' => 'The pig MCP permission was not routed to the native tool runner']]);
                continue;
            }
            $server = $servers[0];
            $authorization = $server['headers'][0]['value'];
            $post = static function (string $method, array $params, string $token) use ($server): string {
                $context = stream_context_create(['http' => [
                    'method' => 'POST',
                    'header' => ['Content-Type: application/json', 'Authorization: ' . $token],
                    'content' => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params], JSON_THROW_ON_ERROR),
                    'ignore_errors' => true, 'timeout' => 4.0,
                ]]);
                return file_get_contents($server['url'], context: $context) ?: '';
            };
            $blocked = $post('tools/list', [], 'Bearer invalid');
            $listed = $post('tools/list', [], $authorization);
            if ($blocked !== '' || !str_contains($listed, 'fixture_tool') || str_contains($listed, 'generate_image')) {
                $send(['id' => $request['id'], 'error' => ['code' => -32000, 'message' => 'Wrong tool bridge scope']]);
                continue;
            }
            $result = $post('tools/call', ['name' => 'fixture_tool', 'arguments' => ['text' => 'echoed']], $authorization);
            $replyText = json_decode($result, true, flags: JSON_THROW_ON_ERROR)['result']['content'][0]['text'];
            $update($id, [
                'sessionUpdate' => 'tool_call_update', 'toolCallId' => 'host-echo', 'title' => 'Host echo', 'status' => 'completed',
            ]);
            $complete = [
                'sessionUpdate' => 'tool_call_update', 'toolCallId' => 'native-search', 'status' => 'completed',
                'rawOutput' => 'fixture payload not for display',
            ];
            $update($id, $complete);
            $update($id, $complete);
            $chunk($id, "answer {$replyText} ({$count}, {$thought})");
        } elseif (str_contains($text, '`image-generator`')) {
            $path = getcwd() . '/fixture-raw-image.png';
            file_put_contents($path, "\x89PNG\r\n\x1a\n" . 'synthetic image bytes');
            $update($id, ['sessionUpdate' => 'tool_call_update', 'rawOutput' => ['path' => $path]]);
            $chunk($id, "Generated: {$path}");
        } else {
            $chunk($id, ($loaded ? 'resumed' : 'fresh') . ":{$count}:{$text}");
        }
        $reply = ['stopReason' => 'end_turn', 'usage' => ['inputTokens' => 10, 'outputTokens' => 2, 'thoughtTokens' => 3]];
    } elseif ($method !== 'session/close' && $method !== 'session/set_model') {
        $send(['id' => $request['id'], 'error' => ['code' => -32601, 'message' => 'Unknown test method']]);
        continue;
    }
    $send(['id' => $request['id'], 'result' => $reply]);
}
