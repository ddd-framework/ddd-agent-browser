<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser;

use DDD\Domain\AI\Entities\Browser\Origins\BrowserOriginTexts;
use DDD\Domain\AI\Services\Browser\Agents\BrowserAgentAnswersService;
use DDD\Domain\AI\Services\Browser\Agents\BrowserAgentSessionsService;
use DDD\Domain\AI\Services\Browser\BrowserOriginRulesService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The pure rules of the web tooling: file links of a snapshot in full, the target of a link's ref, and the address of
 * a named host that the session's page linked or loaded counting as known.
 */
class BrowserWebToolingRulesTest extends TestCase
{
    public function testASnapshotNamesFileLinksOfItsSiteInFullAndLeavesPagesAsPaths(): void
    {
        /** @var BrowserAgentAnswersService $browserAgentAnswersService */
        $browserAgentAnswersService = (new ReflectionClass(BrowserAgentAnswersService::class))->newInstanceWithoutConstructor();
        $expandedText = $browserAgentAnswersService->expandFileLinks(
            "- link \"Preise\" [ref=e12] → /files/preise.pdf\n[Menu](/docs/menu.PDF?v=2) · → /about · → https://cdn.example.org/a.zip · → /very/long…",
            'https://www.example.com/de/page?x=1'
        );
        self::assertStringContainsString('→ https://www.example.com/files/preise.pdf', $expandedText);
        self::assertStringContainsString('[Menu](https://www.example.com/docs/menu.PDF?v=2)', $expandedText);
        self::assertStringContainsString('→ /about ·', $expandedText, 'a page link stays a path');
        self::assertStringContainsString('→ https://cdn.example.org/a.zip', $expandedText);
        self::assertStringContainsString('→ /very/long…', $expandedText, 'a cut path is never completed');
    }

    public function testTheTargetOfALinksRefIsReadFromItsOwnLine(): void
    {
        $snapshotText = "In view (2):\n- link \"Preisliste\" [ref=e12] → /files/preise.pdf\n- button \"Menu\" [ref=e13]";
        self::assertSame('/files/preise.pdf', BrowserAgentSessionsService::findLinkTargetOfRef($snapshotText, 'e12'));
        self::assertNull(BrowserAgentSessionsService::findLinkTargetOfRef($snapshotText, 'e13'), 'a button has no target');
        self::assertNull(BrowserAgentSessionsService::findLinkTargetOfRef('- link "x" [ref=e2] → /a/very-long…', 'e2'), 'a cut target is refused');
        self::assertSame('https://www.example.com/files/preise.pdf', BrowserAgentSessionsService::resolveUrlAgainstPage('/files/preise.pdf', 'https://www.example.com/de/'));
        self::assertNull(BrowserAgentSessionsService::resolveUrlAgainstPage('javascript:void(0)', 'https://www.example.com/'));
        self::assertNull(BrowserAgentSessionsService::resolveUrlAgainstPage('//evil.example/x.pdf', 'https://www.example.com/'));
    }

    public function testAnAddressOfTheNamedHostThatTheSessionPageLinkedIsKnown(): void
    {
        $browserOriginRulesService = new BrowserOriginRulesService();
        $browserOriginTexts = BrowserOriginTexts::fromTexts(['Download the price list of example.com'], ['- link "Preise" [ref=e12] → /files/preise.pdf']);
        $browserOriginTexts->sessionPageUrl = 'https://www.example.com/de/';
        self::assertTrue($browserOriginRulesService->isUrlOfKnownOrigin('https://www.example.com/files/preise.pdf', $browserOriginTexts));
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://www.example.com/files/other.pdf', $browserOriginTexts), 'a path no result showed');

        $otherHostTexts = BrowserOriginTexts::fromTexts(['Download the price list of example.com'], ['→ /files/preise.pdf']);
        $otherHostTexts->sessionPageUrl = 'https://other.example.org/';
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://other.example.org/files/preise.pdf', $otherHostTexts), 'a host the operator never named');

        $withoutSessionTexts = BrowserOriginTexts::fromTexts(['Download the price list of example.com'], ['→ /files/preise.pdf']);
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://www.example.com/files/preise.pdf', $withoutSessionTexts), 'no session page, no link of it');
    }
}
