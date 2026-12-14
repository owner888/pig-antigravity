<?php

declare(strict_types=1);

namespace PigAntigravity\Acp;

use DateTimeImmutable;
use Pig\Async\AbortSignal;
use Pig\CodingAgent\Usage\UsageGroup;
use Pig\CodingAgent\Usage\UsageMeter;
use Pig\CodingAgent\Usage\UsageReport;

/** The CLI's tab-separated quota pools are drawn by pig's existing usage UI. */
final class Usage
{
    public static function fetch(?AbortSignal $signal = null): UsageReport
    {
        return self::parse(Cli::run(['usage'], $signal));
    }

    public static function parse(string $stdout): UsageReport
    {
        $pools = [];
        foreach (preg_split('/\R/u', $stdout) ?: [] as $line) {
            $columns = array_map(trim(...), explode("\t", trim($line)));
            if (count($columns) < 3) {
                continue;
            }
            [$pool, $label, $percent] = $columns;
            $pools[$pool] ??= [];
            if (preg_match('/\A(\d+(?:\.\d+)?)%\z/', $percent, $match) !== 1 || (float) $match[1] > 100) {
                continue;
            }
            $resetText = $columns[3] ?? '';
            $reset = preg_match('/\A\d{4}-\d{2}-\d{2}T/', $resetText) === 1 ? new DateTimeImmutable($resetText) : null;
            $short = match (true) {
                preg_match('/five.hour|5.hour|\b5h\b/i', $label) === 1 => '5h',
                stripos($label, 'week') !== false => 'wk',
                stripos($label, 'month') !== false => 'mo',
                default => null,
            };
            $pools[$pool][] = new UsageMeter($label, (float) $match[1] / 100, $reset?->getTimestamp() === 0 ? null : $reset, short: $short);
        }
        $groups = [];
        foreach ($pools as $pool => $meters) {
            if ($meters !== []) {
                $groups[] = new UsageGroup($meters, (string) $pool);
            }
        }

        return $groups === [] ? UsageReport::note('No usage data reported by `agy usage`.') : new UsageReport($groups);
    }
}
