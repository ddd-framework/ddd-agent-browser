<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser\OwnPages;

use DDD\Domain\AI\Entities\Browser\Agents\BrowserPageScreenshotPart;
use DDD\Domain\AI\Entities\Browser\Pages\BrowserOwnPageRenderRequest;
use DDD\Domain\AI\Entities\Browser\Pages\BrowserPageScreenshot;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionRequest;
use DDD\Domain\AI\Repo\Argus\Browser\Pages\ArgusBrowserPageScreenshot;
use DDD\Domain\AI\Services\Browser\Agents\BrowserAgentPagesService;
use DDD\Domain\AI\Services\Browser\BrowserRendererService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Libs\JWTPayload;
use DDD\Tests\Browser\Fakes\OwnPageBrowserRendererService;
use PHPUnit\Framework\TestCase;

/**
 * The backend's own pages: a private host of `AI.Browser.renderer.backendAllowedPrivateHosts` is rendered only through
 * renderOwnPage() with a signed own-page token; the image and the window value of one load are read back; every other
 * path (sessions, page tools, downloads) keeps refusing the host.
 */
class BrowserOwnPageRenderTest extends TestCase
{
    /** @var string A 1×1 PNG */
    public const string BASE64_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    public const string SIGNING_KEY = 'own-page-test-signing-key-0123456789';

    protected mixed $signingKeyBefore = null;

    protected function setUp(): void
    {
        $this->signingKeyBefore = $_ENV[JWTPayload::ENV_HASH_KEY] ?? null;
        $_ENV[JWTPayload::ENV_HASH_KEY] = static::SIGNING_KEY;
        Config::overrideSettingForTest(BrowserRendererService::SETTING_BACKEND_ALLOWED_PRIVATE_HOSTS, ['Preview.Example.Internal', '10.20.30.40', '*.example.internal', 'draft.example.internal:8080', '[FD00:0::05]:8443', 'FD00:0:0::7', 'https://scheme.example.internal', 'port.example.internal:0', 'path.example.internal/x', 'big.example.internal:65536']);
    }

    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        if ($this->signingKeyBefore === null) {
            unset($_ENV[JWTPayload::ENV_HASH_KEY]);
        } else {
            $_ENV[JWTPayload::ENV_HASH_KEY] = $this->signingKeyBefore;
        }
    }

    protected function createRequest(string $url, ?string $readWindowValue = 'pageMetrics'): BrowserOwnPageRenderRequest
    {
        $browserOwnPageRenderRequest = new BrowserOwnPageRenderRequest();
        $browserOwnPageRenderRequest->url = $url;
        $browserOwnPageRenderRequest->viewportWidth = 390;
        $browserOwnPageRenderRequest->readWindowValue = $readWindowValue;
        $browserOwnPageRenderRequest->maxPageHeight = 10000;
        return $browserOwnPageRenderRequest;
    }

    protected function createOkAnswer(): object
    {
        return (object)['status' => 200, 'data' => (object)[
            'reason' => 'OK', 'content' => static::BASE64_PNG, 'finalUrl' => 'http://10.20.30.40/drafts/7', 'statusCode' => 200,
            'viewport' => (object)['innerWidth' => 390, 'innerHeight' => 900, 'clientWidth' => 375, 'devicePixelRatio' => 1],
            'windowValue' => (object)['name' => 'pageMetrics', 'reason' => 'OK', 'json' => '{"heights":[1200,3400],"label":"Entwurf"}', 'bytes' => 40, 'waitedMs' => 310],
        ]];
    }

    public function testTheAllowListHoldsExactHostsOnly(): void
    {
        $browserRendererService = new OwnPageBrowserRendererService();
        self::assertSame(
            ['preview.example.internal', '10.20.30.40', 'draft.example.internal:8080', '[fd00::5]:8443', 'fd00::7'],
            $browserRendererService->getBackendAllowedPrivateHosts(),
            'canonical forms; a wildcard, a scheme, a path or an invalid port is left out'
        );
        self::assertTrue($browserRendererService->isBackendAllowedPrivateHost('https://PREVIEW.example.internal./draft'));
        self::assertFalse($browserRendererService->isBackendAllowedPrivateHost('https://other.preview.example.internal/'));
        self::assertFalse($browserRendererService->isBackendAllowedPrivateHost('ftp://10.20.30.40/'));
    }

    public function testAnEntryWithoutAPortOpens80And443AndAnEntryWithAPortThatPortAlone(): void
    {
        $browserRendererService = new OwnPageBrowserRendererService();
        self::assertTrue($browserRendererService->isBackendAllowedPrivateHost('http://preview.example.internal/draft'));
        self::assertTrue($browserRendererService->isBackendAllowedPrivateHost('https://preview.example.internal:443/draft'));
        self::assertTrue($browserRendererService->isBackendAllowedPrivateHost('http://preview.example.internal:443/draft'), '443 is one of the default ports');
        self::assertFalse($browserRendererService->isBackendAllowedPrivateHost('http://preview.example.internal:8080/draft'), 'a host without a port: 80 and 443 only');
        self::assertFalse($browserRendererService->isBackendAllowedPrivateHost('http://10.20.30.40:9000/'));
        self::assertTrue($browserRendererService->isBackendAllowedPrivateHost('http://draft.example.internal:8080/draft'));
        self::assertFalse($browserRendererService->isBackendAllowedPrivateHost('http://draft.example.internal/draft'), 'an entry with a port: not 80');
        self::assertFalse($browserRendererService->isBackendAllowedPrivateHost('https://draft.example.internal/draft'), 'nor 443');
        self::assertFalse($browserRendererService->isBackendAllowedPrivateHost('http://draft.example.internal:8081/draft'));
    }

    public function testIpv6LiteralsAreComparedInTheirCanonicalForm(): void
    {
        $browserRendererService = new OwnPageBrowserRendererService();
        self::assertTrue($browserRendererService->isBackendAllowedPrivateHost('https://[fd00::5]:8443/draft'));
        self::assertTrue($browserRendererService->isBackendAllowedPrivateHost('https://[FD00:0000:0:0::5]:8443/draft'), 'another spelling of the same address');
        self::assertFalse($browserRendererService->isBackendAllowedPrivateHost('https://[fd00::5]/draft'), 'the entry names port 8443 alone');
        self::assertTrue($browserRendererService->isBackendAllowedPrivateHost('http://[fd00:0::0:7]/draft'));
        self::assertFalse($browserRendererService->isBackendAllowedPrivateHost('http://[fd00::8]/draft'));
    }

    public function testAnAllowedPrivateHostIsRenderedWithASignedTokenOfExactlyItsUrl(): void
    {
        $browserRendererService = new OwnPageBrowserRendererService();
        $browserRendererService->scriptedAnswer = $this->createOkAnswer();
        $pageScreenshot = $browserRendererService->renderOwnPage($this->createRequest('http://10.20.30.40/drafts/7'));
        self::assertNull($pageScreenshot->failureReason);
        self::assertSame(static::BASE64_PNG, $pageScreenshot->content);
        self::assertSame(['heights' => [1200, 3400], 'label' => 'Entwurf'], $pageScreenshot->getWindowValue());
        self::assertSame(BrowserRendererContract::REASON_OK, $pageScreenshot->windowValueReason);
        self::assertSame(390, $pageScreenshot->viewportInnerWidth);
        self::assertSame(1.0, $pageScreenshot->devicePixelRatio);
        $sentBody = $browserRendererService->sentBodies[0];
        self::assertSame('pageMetrics', $sentBody['readWindowValue']);
        self::assertSame(390, $sentBody['viewportWidth']);
        self::assertSame(10000, $sentBody['maxPageHeight']);
        self::assertSame(1, $sentBody['density']);
        self::assertSame('caller-token', $browserRendererService->sentHeaders[0][BrowserRendererContract::TOKEN_HEADER]);
        $claims = JWTPayload::getParametersFromJWT($sentBody['ownPageToken'], BrowserRendererContract::OWN_PAGE_TOKEN_PURPOSE);
        self::assertSame(['url' => 'http://10.20.30.40/drafts/7'], $claims);
        self::assertFalse(JWTPayload::getParametersFromJWT($sentBody['ownPageToken']), 'never a plain (login) token');
        self::assertFalse(JWTPayload::getParametersFromJWT($sentBody['ownPageToken'], 'clouddrive.content'), 'never a token of another purpose');
    }

    public function testTheRendererVerifiesTheTokenWithTheDerivedKeyAlone(): void
    {
        $browserRendererService = new OwnPageBrowserRendererService();
        $browserRendererService->scriptedAnswer = $this->createOkAnswer();
        $browserRendererService->renderOwnPage($this->createRequest('http://10.20.30.40/drafts/7'));
        [$headerSegment, $payloadSegment, $signatureSegment] = explode('.', $browserRendererService->sentBodies[0]['ownPageToken']);
        // RENDER_OWN_PAGE_TOKEN_KEY: the hex of the purpose key, as README › "Own pages on non-public hosts" derives it
        $derivedKeyHex = hash_hmac('sha256', 'ddd-jwt-purpose:' . BrowserRendererContract::OWN_PAGE_TOKEN_PURPOSE, static::SIGNING_KEY);
        $expectedSignature = rtrim(strtr(base64_encode(hash_hmac('sha256', $headerSegment . '.' . $payloadSegment, (string)hex2bin($derivedKeyHex), true)), '+/', '-_'), '=');
        self::assertSame($expectedSignature, $signatureSegment);
        $header = json_decode(base64_decode(strtr($headerSegment, '-_', '+/')), true);
        self::assertSame('HS256', $header['alg']);
        $claims = json_decode(base64_decode(strtr($payloadSegment, '-_', '+/')), true);
        self::assertSame(BrowserRendererContract::OWN_PAGE_TOKEN_PURPOSE, $claims['jwtPurpose']);
        self::assertLessThanOrEqual(time() + BrowserRendererContract::OWN_PAGE_TOKEN_SECONDS + 1, $claims['expiresAt']);
    }

    public function testAPublicPageGetsNoTokenAndAPrivateHostOffTheListNoCall(): void
    {
        $browserRendererService = new OwnPageBrowserRendererService();
        $pageScreenshot = $browserRendererService->renderOwnPage($this->createRequest('http://10.99.0.1/drafts/7'));
        self::assertSame(BrowserRendererContract::REASON_BLOCKED, $pageScreenshot->failureReason);
        self::assertSame([], $browserRendererService->sentBodies);
        $browserRendererService->scriptedAnswer = $this->createOkAnswer();
        $browserRendererService->renderOwnPage($this->createRequest('https://93.184.215.14/'));
        self::assertArrayNotHasKey('ownPageToken', $browserRendererService->sentBodies[0], 'a public page needs no token');
    }

    public function testARendererWithoutTheFeaturesOrAnInvalidNameIsNeverCalled(): void
    {
        $browserRendererService = new OwnPageBrowserRendererService();
        $browserRendererService->statelessFeatures = [BrowserRendererContract::FEATURE_WINDOW_VALUE];
        self::assertSame(BrowserPageScreenshot::REASON_FEATURE_UNAVAILABLE, $browserRendererService->renderOwnPage($this->createRequest('http://10.20.30.40/'))->failureReason, 'no ownPageHosts');
        $browserRendererService->statelessFeatures = [];
        self::assertSame(BrowserPageScreenshot::REASON_FEATURE_UNAVAILABLE, $browserRendererService->renderOwnPage($this->createRequest('https://93.184.215.14/'))->failureReason, 'no windowValue');
        $browserRendererService->statelessFeatures = [BrowserRendererContract::FEATURE_WINDOW_VALUE, BrowserRendererContract::FEATURE_OWN_PAGE_HOSTS];
        foreach (['window.x', 'x[0]', 'alert(1)', '__proto__', str_repeat('x', 65)] as $invalidName) {
            self::assertSame(BrowserRendererContract::REASON_INVALID_OPTION, $browserRendererService->renderOwnPage($this->createRequest('http://10.20.30.40/', $invalidName))->failureReason, $invalidName);
        }
        self::assertSame(BrowserRendererContract::REASON_INVALID_OPTION, $browserRendererService->renderOwnPage($this->createRequest('file:///etc/passwd'))->failureReason);
        self::assertSame([], $browserRendererService->sentBodies);
    }

    public function testAValueThatNeverAppearsKeepsTheImageAndNamesItsReason(): void
    {
        $browserRendererService = new OwnPageBrowserRendererService();
        $browserRendererService->scriptedAnswer = (object)['status' => 200, 'data' => (object)[
            'reason' => 'OK', 'content' => static::BASE64_PNG,
            'windowValue' => (object)['name' => 'pageMetrics', 'reason' => BrowserRendererContract::REASON_WINDOW_VALUE_NOT_SET, 'waitedMs' => 10000],
        ]];
        $pageScreenshot = $browserRendererService->renderOwnPage($this->createRequest('http://10.20.30.40/'));
        self::assertSame(static::BASE64_PNG, $pageScreenshot->content);
        self::assertSame(BrowserRendererContract::REASON_WINDOW_VALUE_NOT_SET, $pageScreenshot->windowValueReason);
        self::assertNull($pageScreenshot->windowValueJson);
        self::assertNull($pageScreenshot->getWindowValue());
        $browserRendererService->scriptedAnswer = (object)['status' => 200, 'data' => (object)['reason' => BrowserRendererContract::REASON_OWN_PAGE_REFUSED]];
        self::assertSame(BrowserRendererContract::REASON_OWN_PAGE_REFUSED, $browserRendererService->renderOwnPage($this->createRequest('http://10.20.30.40/'))->failureReason);
    }

    public function testEveryOtherPathKeepsRefusingTheAllowedPrivateHost(): void
    {
        $browserRendererService = new OwnPageBrowserRendererService();
        self::assertFalse($browserRendererService->isPublicHttpUrl('http://10.20.30.40/drafts/7'));
        // a session navigation (a model's or a conversation's URL)
        $browserSessionRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_NAVIGATE);
        $browserSessionRequest->url = 'http://10.20.30.40/drafts/7';
        self::assertSame(BrowserRendererContract::REASON_BLOCKED, $browserRendererService->runSessionAction($browserSessionRequest)->reason);
        // a download stream
        $targetPath = tempnam(sys_get_temp_dir(), 'own-page-');
        self::assertSame(BrowserRendererContract::REASON_BLOCKED, $browserRendererService->fetchToFile('http://10.20.30.40/file.pdf', 0, $targetPath, 10, 5)->reason);
        @unlink($targetPath);
        // the page tool: refused before any render, and its call never carries a token or a window value
        self::assertSame(BrowserPageScreenshotPart::REASON_NOT_PUBLIC, (new BrowserAgentPagesService())->findScreenshotRefusalReasonOfHost('http://10.20.30.40/drafts/7'));
        // the page tools' call as BrowserRendererService::createPageScreenshotCall() prepares it
        $argusBrowserPageScreenshot = new ArgusBrowserPageScreenshot();
        $argusBrowserPageScreenshot->prepareCall($browserRendererService->getBaseUrl(), $browserRendererService->getCallerToken(), 40);
        $argusBrowserPageScreenshot->url = 'http://10.20.30.40/drafts/7';
        self::assertFalse($argusBrowserPageScreenshot->hasOwnPageToken());
        self::assertArrayNotHasKey('ownPageToken', $argusBrowserPageScreenshot->buildRendererBody());
        self::assertArrayNotHasKey('readWindowValue', $argusBrowserPageScreenshot->buildRendererBody());
    }

    public function testWindowValueNamesAreIdentifiersOnly(): void
    {
        self::assertTrue(BrowserRendererContract::isValidWindowValueName('pageMetrics'));
        self::assertTrue(BrowserRendererContract::isValidWindowValueName('_m$1'));
        foreach ([null, '', '1x', 'a.b', 'a[0]', 'a b', 'constructor', str_repeat('x', 65)] as $invalidName) {
            self::assertFalse(BrowserRendererContract::isValidWindowValueName($invalidName), (string)$invalidName);
        }
    }
}
