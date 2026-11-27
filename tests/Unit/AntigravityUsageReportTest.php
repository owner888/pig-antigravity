<?php

declare(strict_types=1);

namespace PigAntigravity\Test\Unit;

use PHPUnit\Framework\TestCase;
use Pig\CodingAgent\Usage\UsageView;
use PigAntigravity\QuotaClient;

/** The quota pools as pig's usage report: `/usage antigravity` is `/antigravity.usage` with pig's window names. */
final class AntigravityUsageReportTest extends TestCase
{
    public function testThePoolsReadAsTheSummaryDoes(): void
    {
        // The summary counts its resets from the clock; so does the report, from the same second.
        $now = time();
        $usage = [
            'planLabel' => 'Google AI Ultra (g1-ultra-lite-tier)',
            'quotaError' => null,
            'groups' => [
                ['displayName' => 'Gemini Models', 'description' => 'Models within this group: Gemini 4 Argon', 'buckets' => [
                    ['displayName' => 'Weekly Limit Remaining', 'remainingFraction' => 0.992, 'resetTime' => gmdate('c', $now + 5 * 86_400 + 21 * 3600)],
                    ['displayName' => 'Five Hour Limit Remaining', 'remainingFraction' => 1.0, 'resetTime' => null],
                ]],
                ['displayName' => 'Claude and GPT models', 'description' => null, 'buckets' => [
                    ['displayName' => 'Weekly Limit Remaining', 'remainingFraction' => 0.15, 'resetTime' => null],
                ]],
            ],
        ];

        $report = QuotaClient::usageReport($usage);

        // The plan, the pools and their bars as `/antigravity.usage` has them — under pig's names for
        // the windows, the same as every other provider's.
        $summary = QuotaClient::formatUsageSummary($usage);
        $this->assertSame(
            str_replace(['Weekly Limit Remaining', 'Five Hour Limit Remaining'], ['Weekly limit', '5-hour limit'], $summary),
            UsageView::text($report, now: $now),
        );
        $this->assertSame('Antigravity: Gemini wk 99.2% 5h 100% · Claude wk 15%', UsageView::statusLine('Antigravity', $report));
    }

    public function testNoGroupsIsTheSummarysNote(): void
    {
        $report = QuotaClient::usageReport(['planLabel' => null, 'groups' => [], 'quotaError' => 'SUBSCRIPTION_REQUIRED']);

        $this->assertSame([], $report->groups);
        $this->assertStringContainsString('needs a paid subscription', (string) $report->note);
    }
}
