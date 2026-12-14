<?php

declare(strict_types=1);

namespace PigAntigravity\Acp;

use Closure;
use Pig\Ai\Extension\OauthFlow;
use Pig\Ai\Utils\Oauth\OauthCredentials;
use Pig\Async\AbortSignal;
use PigAntigravity\Models;

/** The pig credential is a compatibility marker, never a Google credential. */
final class Login implements OauthFlow
{
    #[\Override]
    public function id(): string
    {
        return Models::PROVIDER;
    }

    #[\Override]
    public function label(): string
    {
        return 'Antigravity (official agy ACP)';
    }

    #[\Override]
    public function isSubscription(): bool
    {
        return true;
    }

    #[\Override]
    public function login(
        Closure $onAuth,
        Closure $onPrompt,
        ?Closure $onProgress = null,
        ?AbortSignal $signal = null,
        ?Closure $onSelect = null,
    ): ?OauthCredentials {
        $onProgress?->__invoke('Launching official `agy acp --login`…');
        Cli::run(['acp', '--login'], $signal, 300.0);

        return self::marker();
    }

    #[\Override]
    public function refresh(OauthCredentials $credentials): OauthCredentials
    {
        return self::marker();
    }

    #[\Override]
    public function apiKey(OauthCredentials $credentials): string
    {
        return Cli::MARKER;
    }

    private static function marker(): OauthCredentials
    {
        return new OauthCredentials(Cli::MARKER, Cli::MARKER, 9_007_199_254_740_991);
    }
}
