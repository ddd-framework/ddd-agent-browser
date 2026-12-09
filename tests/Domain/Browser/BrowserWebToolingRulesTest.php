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

    /**
     * The live case: the operator names the host, the session's snapshot shows the sample PDF in full (a file link is
     * expanded to the page's origin, `www.`), the click with `download: true` ends on an ad interstitial
     * (`#google_vignette`), and the model saves the file by an address in another spelling (no `www.`, `http`, encoded).
     * The address of the named host that the session page linked is known: no operator question.
     */
    public function testAFileLinkTheSessionPageShowedInFullIsKnownInAnotherSpellingAfterAVignette(): void
    {
        $browserOriginRulesService = new BrowserOriginRulesService();
        $snapshotResult = "- link \"Muster-PDF herunterladen\" [ref=e31] → https://www.example.com/wp-content/uploads/2024/05/muster%20vertrag.pdf";
        $clickResult = "Clicked e31 · navigated to https://www.example.com/vorlagen/#google_vignette\nChanged:\n- iframe [ref=f2e1]";
        $browserOriginTexts = BrowserOriginTexts::fromTexts(['Open example.com/vorlagen and download the first sample PDF via the button'], [$snapshotResult, $clickResult]);
        $browserOriginTexts->sessionPageUrl = 'https://www.example.com/vorlagen/#google_vignette';

        self::assertTrue($browserOriginRulesService->isUrlOfKnownOrigin('https://www.example.com/wp-content/uploads/2024/05/muster%20vertrag.pdf', $browserOriginTexts), 'the shown address');
        self::assertTrue($browserOriginRulesService->isUrlOfKnownOrigin('https://example.com/wp-content/uploads/2024/05/muster%20vertrag.pdf', $browserOriginTexts), 'without www.');
        self::assertTrue($browserOriginRulesService->isUrlOfKnownOrigin('http://example.com/wp-content/uploads/2024/05/muster vertrag.pdf', $browserOriginTexts), 'http, decoded');
        $jsonEscapedTexts = BrowserOriginTexts::fromTexts(
            $browserOriginTexts->operatorTexts,
            ['{"text":"→ https:\\/\\/www.example.com\\/wp-content\\/uploads\\/2024\\/05\\/muster%20vertrag.pdf"}']
        );
        $jsonEscapedTexts->sessionPageUrl = $browserOriginTexts->sessionPageUrl;
        self::assertTrue($browserOriginRulesService->isUrlOfKnownOrigin('https://example.com/wp-content/uploads/2024/05/muster%20vertrag.pdf', $jsonEscapedTexts), 'a JSON-escaped result');

        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://example.com/wp-content/uploads/2024/05/other.pdf', $browserOriginTexts), 'a path no result showed');
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://example.com/wp-content/uploads/2024/05/muster%20vertrag.pdf?leak=1', $browserOriginTexts), 'a query appended');
        $otherHostShown = BrowserOriginTexts::fromTexts($browserOriginTexts->operatorTexts, ['→ https://cdn.example.org/wp-content/uploads/2024/05/muster%20vertrag.pdf']);
        $otherHostShown->sessionPageUrl = $browserOriginTexts->sessionPageUrl;
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://example.com/wp-content/uploads/2024/05/muster%20vertrag.pdf', $otherHostShown), 'the path shown on another host');
        $hostOnlyNamed = BrowserOriginTexts::fromTexts($browserOriginTexts->operatorTexts, [$clickResult]);
        $hostOnlyNamed->sessionPageUrl = $browserOriginTexts->sessionPageUrl;
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://example.com/wp-content/uploads/2024/05/muster%20vertrag.pdf', $hostOnlyNamed), 'the named host alone is not enough: the session page must have shown the address');
    }

    /**
     * The looser spelling of a known address never makes an address of another host known: a host that only starts or
     * ends like the named one, a backslash or user info a browser reads as another host, another port, a trailing dot,
     * and a page that plants an address of another host in a JSON- or HTML-escaped form.
     */
    public function testAnAddressOfAnotherHostNeverCountsAsLinkedBySessionPage(): void
    {
        $browserOriginRulesService = new BrowserOriginRulesService();
        $operatorTexts = ['Open example.com/vorlagen and download the sample PDF'];
        $sessionPageUrl = 'https://www.example.com/vorlagen/';
        $resultTexts = [
            '- link "PDF" [ref=e31] → https://www.example.com/files/a.pdf',
            '{"href":"https:\\/\\/www.evil-example.com\\/files\\/a.pdf","other":"https:\\/\\/example.com.evil.net\\/files\\/a.pdf"}',
            '<a href="http://evil.net/files/a.pdf?x=1&amp;y=2">',
        ];
        $browserOriginTexts = BrowserOriginTexts::fromTexts($operatorTexts, $resultTexts);
        $browserOriginTexts->sessionPageUrl = $sessionPageUrl;

        self::assertTrue($browserOriginRulesService->isUrlOfKnownOrigin('http://example.com/files/a.pdf', $browserOriginTexts), 'the named host in another spelling');
        foreach ([
            'https://www.evil-example.com/files/a.pdf' => 'a host ending like the named one',
            'https://example.com.evil.net/files/a.pdf' => 'a host starting like the named one',
            'https://evil.net/files/a.pdf?x=1&y=2' => 'an escaped address of another host',
            'https://evil.net\\@example.com/files/a.pdf' => 'a backslash: a browser goes to evil.net',
            'https://evil.net@example.com/files/a.pdf' => 'user info before the host',
            'https://example.com:8443/files/a.pdf' => 'another port',
            'https://example.com./files/a.pdf' => 'a trailing dot is another spelling of the host, asked',
        ] as $url => $reason) {
            self::assertFalse($browserOriginRulesService->isUrlOfNamedHostSeenOnSessionPage($url, $browserOriginTexts), $reason);
        }
        self::assertNull($browserOriginRulesService->extractHost('https://evil.net\\@example.com/'), 'a browser reads the backslash as a slash');

        $plantedTexts = BrowserOriginTexts::fromTexts(['Look at evil.net and example.com'], []);
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://evil.net\\@example.com/', $plantedTexts), 'no bare start page of example.com for a browser');
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://example.com:8443/', $plantedTexts), 'the start page of a named host on another port');
        self::assertTrue($browserOriginRulesService->isUrlOfKnownOrigin('https://example.com:443/', $plantedTexts), 'the default port');
    }
}
