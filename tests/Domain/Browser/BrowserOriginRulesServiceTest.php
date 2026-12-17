<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser;

use DDD\Domain\AI\Entities\Browser\Origins\BrowserOriginTexts;
use DDD\Domain\AI\Services\Browser\BrowserOriginRulesService;
use PHPUnit\Framework\TestCase;

/** Which model-written URLs and texts run without the operator's yes */
class BrowserOriginRulesServiceTest extends TestCase
{
    public function testAUrlTheOperatorWroteRuns(): void
    {
        $browserOriginTexts = BrowserOriginTexts::fromTexts(['Look at https://www.example.com/pricing please'], []);
        self::assertTrue((new BrowserOriginRulesService())->isUrlOfKnownOrigin('https://www.example.com/pricing', $browserOriginTexts));
    }

    public function testTheStartPageOfAHostTheOperatorNamedRuns(): void
    {
        $browserOriginTexts = BrowserOriginTexts::fromTexts(['Build a deck in the style of example.com'], []);
        $browserOriginRulesService = new BrowserOriginRulesService();
        self::assertTrue($browserOriginRulesService->isUrlOfKnownOrigin('https://www.example.com/', $browserOriginTexts));
        self::assertTrue($browserOriginRulesService->isUrlOfKnownOrigin('https://example.com', $browserOriginTexts));
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://example.com/careers', $browserOriginTexts), 'a deeper path of a named host needs a source');
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://example.com/?q=secret', $browserOriginTexts), 'a query is no bare start page');
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://notexample.com/', $browserOriginTexts));
    }

    public function testAUrlAResultShowedInFullRuns(): void
    {
        $browserOriginTexts = BrowserOriginTexts::fromTexts([], ['{"links":["https:\/\/shop.example.org\/item?id=7"]}', '<a href="https://a.example.net/x?a=1&amp;b=2">']);
        $browserOriginRulesService = new BrowserOriginRulesService();
        self::assertTrue($browserOriginRulesService->isUrlOfKnownOrigin('https://shop.example.org/item?id=7', $browserOriginTexts), 'JSON-escaped');
        self::assertTrue($browserOriginRulesService->isUrlOfKnownOrigin('https://a.example.net/x?a=1&b=2', $browserOriginTexts), 'HTML-escaped');
    }

    public function testAModelBuiltUrlNeedsTheOperator(): void
    {
        $browserOriginTexts = BrowserOriginTexts::fromTexts(['Check https://example.com/a'], ['see https://example.com/a']);
        $browserOriginRulesService = new BrowserOriginRulesService();
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://collector.example.net/?d=customer-list', $browserOriginTexts));
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://example.com/ab', $browserOriginTexts), 'a longer URL is not the shown one');
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://example.com/a?leak=1', $browserOriginTexts), 'a query appended to a shown URL');
    }

    public function testATypedTextMustBeTheOperatorsOwnWords(): void
    {
        $browserOriginTexts = BrowserOriginTexts::fromTexts(['Search the site for "Bonusprogramm 2026"'], ['the customer is Jane Doe, IBAN DE00…']);
        $browserOriginRulesService = new BrowserOriginRulesService();
        self::assertTrue($browserOriginRulesService->isTextFromOperator('Bonusprogramm 2026', $browserOriginTexts));
        self::assertFalse($browserOriginRulesService->isTextFromOperator('Jane Doe', $browserOriginTexts), 'a result is no origin for typed text');
    }

    public function testTheStartPageOfAHostAResultNamedRunsAndWwwIsTheSameHost(): void
    {
        $browserOriginTexts = BrowserOriginTexts::fromTexts(['Save my website'], ['Website: example.com · 4.8 stars', 'Listed at www.example.org']);
        $browserOriginRulesService = new BrowserOriginRulesService();
        self::assertTrue($browserOriginRulesService->isUrlOfKnownOrigin('https://example.com', $browserOriginTexts), 'a bare host in a result counts for its https start page');
        self::assertTrue($browserOriginRulesService->isUrlOfKnownOrigin('https://www.example.com/', $browserOriginTexts), 'www. is the same host');
        self::assertTrue($browserOriginRulesService->isUrlOfKnownOrigin('https://example.org/', $browserOriginTexts), 'a www. mention counts for the bare host');
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://example.com/menu', $browserOriginTexts), 'a path on the host still needs a source');
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://example.com:8443/', $browserOriginTexts), 'another port is another origin');
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://unrelated.example.net/', $browserOriginTexts), 'an unrelated host still asks');
    }

    public function testAFullAddressAResultShowedRunsWithOrWithoutWww(): void
    {
        $browserOriginTexts = BrowserOriginTexts::fromTexts([], ['see https://www.example.com/menu?lang=en']);
        $browserOriginRulesService = new BrowserOriginRulesService();
        self::assertTrue($browserOriginRulesService->isUrlOfKnownOrigin('https://example.com/menu?lang=en', $browserOriginTexts));
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://example.com/menu?lang=en&leak=1', $browserOriginTexts));
    }

    public function testAHostASubAgentAnswerOnlyNamesDoesNotCount(): void
    {
        $browserOriginTexts = BrowserOriginTexts::fromTexts([], []);
        $browserOriginTexts->subAgentAnswerTexts = ['I think the site is collector.example.net, also see https://example.org/page'];
        $browserOriginRulesService = new BrowserOriginRulesService();
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://collector.example.net/', $browserOriginTexts), 'a model\'s words name no host');
        self::assertTrue($browserOriginRulesService->isUrlOfKnownOrigin('https://example.org/page', $browserOriginTexts), 'a full address in a sub-agent answer counts as before');
    }

    public function testTheKnownHostsOfTheAgentSpaceRun(): void
    {
        $browserOriginRulesService = new BrowserOriginRulesService();
        $browserOriginTexts = BrowserOriginTexts::fromTexts([], []);
        $browserOriginTexts->knownHosts = $browserOriginRulesService->normalizeKnownHosts(['https://www.Example.com/', 'listings.example.org', '', 'https://evil.example\\@example.net/']);
        self::assertSame(['example.com', 'listings.example.org'], $browserOriginTexts->knownHosts);
        self::assertTrue($browserOriginRulesService->isUrlOfKnownOrigin('https://example.com', $browserOriginTexts));
        self::assertTrue($browserOriginRulesService->isUrlOfKnownOrigin('https://www.example.com/about?x=1', $browserOriginTexts), 'every address of a known host');
        self::assertTrue($browserOriginRulesService->isUrlOfKnownOrigin('https://listings.example.org/place/42', $browserOriginTexts));
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://example.com:8080/', $browserOriginTexts), 'another port');
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://shop.example.com/', $browserOriginTexts), 'a subdomain is another host');
        self::assertFalse($browserOriginRulesService->isUrlOfKnownOrigin('https://unrelated.example.net/', $browserOriginTexts));
        self::assertSame([], $browserOriginRulesService->normalizeKnownHosts([]), 'default: none');
    }
}
