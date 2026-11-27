<?php

declare(strict_types=1);

namespace PigAntigravity;

/**
 * The web UI's accounts panel, as blocks for `ExtensionApi::registerWebPanel()`: the sign-ins
 * `antigravity-accounts.json` keeps — which one is live, when each token runs out — with a button
 * to use, remove or rotate them. The quota pools are not drawn here: they are pig's web Usage panel
 * (`registerUsage()`, `QuotaClient::usageReport()`), drawn as every plan's are.
 *
 * It used to be written into the page (`accounts.js`, its strings in the page's `i18n.js`); the
 * page now draws whatever an extension describes, and what is Antigravity's lives here. Its strings
 * are here too, in the two languages the page ships.
 */
final class AccountsPanel
{
    public const string ID = 'antigravity.accounts';

    public const array TITLE = ['en' => 'Antigravity Accounts', 'zh-CN' => 'Antigravity 账号管理'];

    /**
     * The name of its entry in the header's ⋯ menu: the plugin's, rather than "Accounts", which pig
     * web's own accounts are called in the same menu.
     */
    public const array LABEL = ['en' => 'Antigravity', 'zh-CN' => 'Antigravity'];

    private const array STRINGS = [
        'en' => [
            'rotate' => 'Rotate',
            'rotate_title' => 'Switch to the next account',
            'no_accounts' => 'No Antigravity accounts. Run /login antigravity in the terminal.',
            'active' => 'active',
            'use' => 'Use',
            'remove' => 'Remove',
            'remove_title' => 'Forget this account',
            'remove_confirm' => 'Forget {email}? Its tokens are removed from this machine.',
            'token_expired' => 'token expired',
            'token_left_m' => 'token {m}m left',
            'token_left_h' => 'token {h}h left',
            'no_such_account' => "No account called '{id}'.",
            'nothing_to_rotate' => 'Only one Antigravity account; nothing to rotate to.',
        ],
        'zh-CN' => [
            'rotate' => '轮换',
            'rotate_title' => '切换到下一个可用账号',
            'no_accounts' => '暂无 Antigravity 账号。请在终端执行 /login antigravity。',
            'active' => '使用中',
            'use' => '启用',
            'remove' => '移除',
            'remove_title' => '从本机移除此账号',
            'remove_confirm' => '确定要移除账号 {email} 吗？其登录凭据将从本机移除。',
            'token_expired' => '令牌已过期',
            'token_left_m' => '令牌剩余 {m} 分钟',
            'token_left_h' => '令牌剩余 {h} 小时',
            'no_such_account' => '没有名为 {id} 的账号。',
            'nothing_to_rotate' => '只有一个 Antigravity 账号，无可轮换。',
        ],
    ];

    /** A string in `$locale` — Chinese for any `zh`, else English — with its `{params}` filled in. */
    public static function say(string $locale, string $key, array $params = []): string
    {
        $strings = str_starts_with(strtolower($locale), 'zh') ? self::STRINGS['zh-CN'] : self::STRINGS['en'];
        $text = $strings[$key] ?? self::STRINGS['en'][$key] ?? $key;

        foreach ($params as $name => $value) {
            $text = str_replace('{' . $name . '}', (string) $value, $text);
        }

        return $text;
    }

    /**
     * The accounts and the rotate button.
     *
     * @param list<array{id: string, email: string, projectId: ?string, expires: ?int, active: bool}> $rows
     * @param list<string> $problems what the store could not read
     * @return list<array<string, mixed>>
     */
    public static function blocks(array $rows, array $problems, string $locale, ?int $nowMs = null): array
    {
        $nowMs ??= (int) (microtime(true) * 1000);
        $blocks = [];

        if (count($rows) > 1) {
            $blocks[] = ['type' => 'actions', 'actions' => [
                ['label' => self::say($locale, 'rotate'), 'action' => 'rotate', 'title' => self::say($locale, 'rotate_title')],
            ]];
        }

        $blocks[] = [
            'type' => 'list',
            'empty' => self::say($locale, 'no_accounts'),
            'items' => array_map(static function (array $row) use ($locale, $nowMs): array {
                $expired = $row['expires'] !== null && $row['expires'] <= $nowMs;

                return [
                    'title' => $row['email'],
                    'detail' => $row['active'] ? self::say($locale, 'active') : null,
                    'meta' => self::expiryLabel($row['expires'], $locale, $nowMs),
                    'tone' => $expired ? 'error' : 'muted',
                    'active' => $row['active'],
                    'actions' => [
                        ...($row['active'] ? [] : [['label' => self::say($locale, 'use'), 'action' => 'activate', 'args' => ['id' => $row['id']]]]),
                        [
                            'label' => self::say($locale, 'remove'),
                            'action' => 'remove',
                            'args' => ['id' => $row['id']],
                            'tone' => 'danger',
                            'title' => self::say($locale, 'remove_title'),
                            'confirm' => self::say($locale, 'remove_confirm', ['email' => $row['email']]),
                        ],
                    ],
                ];
            }, $rows),
        ];

        foreach ($problems as $problem) {
            $blocks[] = ['type' => 'text', 'text' => $problem, 'tone' => 'error'];
        }

        return $blocks;
    }

    /** How long the token has, as the old page said it: minutes under an hour, else hours. */
    public static function expiryLabel(?int $expiresMs, string $locale, int $nowMs): ?string
    {
        if ($expiresMs === null || $expiresMs === 0) {
            return null;
        }

        $left = $expiresMs - $nowMs;

        if ($left <= 0) {
            return self::say($locale, 'token_expired');
        }

        $minutes = (int) round($left / 60000);

        return $minutes < 60
            ? self::say($locale, 'token_left_m', ['m' => $minutes])
            : self::say($locale, 'token_left_h', ['h' => (int) round($minutes / 60)]);
    }
}
