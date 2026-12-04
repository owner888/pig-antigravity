<?php

declare(strict_types=1);

namespace PigAntigravity;

use Pig\Ai\Utils\Oauth\OauthCredentials;
use RuntimeException;

/** The legacy account-file decoder. Only the core owns account storage and selection now. */
final class Accounts
{
    public const string FILE = 'antigravity-accounts.json';

    /**
     * Reject an entire import if any record is malformed or lacks an identity. The old active
     * marker is intentionally ignored: auth.json alone decides the current account.
     *
     * @return list<OauthCredentials>
     */
    public static function decodeForImport(string $contents): array
    {
        $data = json_decode($contents, true);
        if (!is_array($data) || ($data['version'] ?? null) !== 1 || !is_array($data['accounts'] ?? null)) {
            throw new RuntimeException('Invalid legacy Antigravity accounts file.');
        }

        $accounts = [];
        foreach ($data['accounts'] as $entry) {
            if (!is_array($entry) || !is_string($entry['refresh'] ?? null) || $entry['refresh'] === ''
                || !is_string($entry['access'] ?? null) || !is_int($entry['expires'] ?? null)
                || !is_string($entry['email'] ?? null) || !is_string($entry['projectId'] ?? null) || $entry['projectId'] === '') {
                throw new RuntimeException('A legacy Antigravity account is missing required fields; import stopped.');
            }
            $id = AntigravityOauth::accountId($entry['email']);
            if ($id === null || isset($accounts[$id])) {
                throw new RuntimeException('Legacy Antigravity accounts require unique identities; import stopped.');
            }
            $accounts[$id] = new OauthCredentials(
                $entry['refresh'], $entry['access'], $entry['expires'],
                projectId: $entry['projectId'], email: $entry['email'], accountId: $id,
            );
        }

        return array_values($accounts);
    }
}
