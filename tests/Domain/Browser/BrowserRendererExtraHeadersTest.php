<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser;

use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionRequest;
use DDD\Domain\AI\Services\Browser\BrowserRendererService;
use DDD\Tests\Browser\Fakes\HeaderExposingBrowserPageScreenshot;
use DDD\Tests\Browser\Fakes\PayloadExposingBrowserSessionAnswer;
use DDD\Infrastructure\Libs\Config;
use PHPUnit\Framework\TestCase;

/** The headers of a gateway in front of the renderer go with every call; the package's own headers win */
class BrowserRendererExtraHeadersTest extends TestCase
{
    protected function setUp(): void
    {
        Config::addConfigDirectory(dirname(__DIR__, 3) . '/config/app', true);
    }

    protected function tearDown(): void
    {
        putenv('AGENT_BROWSER_RENDERER_EXTRA_HEADERS');
    }

    public function testTheEnvVariableNamesTheHeadersAndBadEntriesAreLeftOut(): void
    {
        putenv('AGENT_BROWSER_RENDERER_EXTRA_HEADERS={"X-Gateway-Token":"gateway-secret","Bad Name":"x","X-Nested":{"a":1}}');
        self::assertSame(['X-Gateway-Token' => 'gateway-secret'], (new BrowserRendererService())->getExtraHeaders());
    }

    public function testWithoutSettingNoHeadersAreAdded(): void
    {
        self::assertSame([], (new BrowserRendererService())->getExtraHeaders());
    }

    public function testTheSessionCallSendsTheGatewayHeadersBesideItsOwn(): void
    {
        $headers = (new PayloadExposingBrowserSessionAnswer())->findHeadersOfPayload(
            BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_NAVIGATE),
            'caller-token',
            ['X-Gateway-Token' => 'gateway-secret', 'x-render-token' => 'overridden']
        );
        self::assertSame('gateway-secret', $headers['X-Gateway-Token']);
        self::assertSame('caller-token', $headers[BrowserRendererContract::TOKEN_HEADER]);
        self::assertArrayNotHasKey('x-render-token', $headers);
    }

    public function testThePageScreenshotCallSendsTheGatewayHeaders(): void
    {
        $headerExposingBrowserPageScreenshot = new HeaderExposingBrowserPageScreenshot();
        $headerExposingBrowserPageScreenshot->prepareCall('https://renderer.example.test', 'caller-token', 10, ['X-Gateway-Token' => 'gateway-secret']);
        $headers = $headerExposingBrowserPageScreenshot->findRequestHeaders();
        self::assertSame('gateway-secret', $headers['X-Gateway-Token']);
        self::assertSame('caller-token', $headers[BrowserRendererContract::TOKEN_HEADER]);
    }
}
