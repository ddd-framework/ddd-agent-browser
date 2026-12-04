<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser;

use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererDeploymentCheck;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererHealth;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSession;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionAnswer;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionRequest;
use DDD\Domain\AI\Repo\Argus\Browser\Renderer\ArgusBrowserRendererHealth;
use DDD\Domain\AI\Repo\Argus\Browser\Sessions\ArgusBrowserSessionAnswer;
use DDD\Domain\Base\Repo\Argus\Utils\ArgusApiOperation;
use DDD\Symfony\Commands\Browser\BrowserCheckRenderer;
use DDD\Tests\Browser\Fakes\PayloadExposingBrowserSessionAnswer;
use DDD\Tests\Browser\Fakes\WiredBrowserSessionsAdminService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A session renderer of several pods behind one service: the pod fields of `/healthz`, the deploy check's problem line
 * for unreachable peers, the busy answer (429) and the session key form `<incarnation>.<secret>`.
 */
class BrowserRendererPodsTest extends TestCase
{
    /** A session key of a renderer with several pods: 16 hex of the pod's incarnation, a dot, 32 hex secret */
    public const string POD_SESSION_KEY = '0f1e2d3c4b5a6978.0123456789abcdef0123456789abcdef';

    public function testThePodFieldsOfTheHealthAnswerAreRead(): void
    {
        $argusBrowserRendererHealth = new ArgusBrowserRendererHealth();
        $callResponseData = json_decode('{"status":"ok","contractVersion":"' . BrowserRendererContract::CONTRACT_VERSION . '","role":"session","features":["pageCapture","fileFetch"],"pod":{"incarnation":"0f1e2d3c4b5a6978"},"caps":{"prod":4},"draining":true,"peerService":"renderer-peers","peers":{"seen":2,"reachable":1,"checkedAt":"2026-12-04T10:00:00.000Z"}}');
        $argusBrowserRendererHealth->handleLoadResponse($callResponseData);

        self::assertSame('0f1e2d3c4b5a6978', $argusBrowserRendererHealth->podIncarnation);
        self::assertTrue($argusBrowserRendererHealth->isDraining);
        self::assertSame(2, $argusBrowserRendererHealth->peersSeen);
        self::assertSame(1, $argusBrowserRendererHealth->peersReachable);
        self::assertTrue($argusBrowserRendererHealth->missesPeers());
        self::assertTrue($argusBrowserRendererHealth->isReady());
    }

    public function testAHealthAnswerWithoutPodFieldsStaysAsBefore(): void
    {
        $argusBrowserRendererHealth = new ArgusBrowserRendererHealth();
        $callResponseData = (object)['status' => 'ok', 'contractVersion' => BrowserRendererContract::CONTRACT_VERSION, 'role' => 'session', 'features' => []];
        $argusBrowserRendererHealth->handleLoadResponse($callResponseData);

        self::assertNull($argusBrowserRendererHealth->podIncarnation);
        self::assertNull($argusBrowserRendererHealth->isDraining);
        self::assertNull($argusBrowserRendererHealth->peersSeen);
        self::assertNull($argusBrowserRendererHealth->peersReachable);
        self::assertFalse($argusBrowserRendererHealth->missesPeers());
        self::assertTrue($argusBrowserRendererHealth->isReady());
    }

    public function testPodFieldsOfAWrongTypeAreLeftOut(): void
    {
        $argusBrowserRendererHealth = new ArgusBrowserRendererHealth();
        $callResponseData = json_decode('{"status":"ok","pod":"0f1e2d3c4b5a6978","draining":"no","peers":{"seen":"2","reachable":null}}');
        $argusBrowserRendererHealth->handleLoadResponse($callResponseData);

        self::assertNull($argusBrowserRendererHealth->podIncarnation);
        self::assertNull($argusBrowserRendererHealth->isDraining);
        self::assertNull($argusBrowserRendererHealth->peersSeen);
        self::assertNull($argusBrowserRendererHealth->peersReachable);
        self::assertFalse($argusBrowserRendererHealth->missesPeers());
    }

    public function testAPodThatMissesPeersIsAProblemOfTheDeployCheck(): void
    {
        $wiredService = new WiredBrowserSessionsAdminService();
        $wiredService->scriptedRendererService->baseUrl = 'https://renderer.example.test';
        $wiredService->scriptedRendererService->healthByBaseUrl['https://renderer.example.test'] = $this->podHealth(3, 1);

        $deploymentCheck = $wiredService->checkRendererDeployments()->first();

        self::assertContains('the answering pod reaches 1 of 3 peers (NetworkPolicy or token on the peer port, or a pod is starting)', $deploymentCheck->problems);
        self::assertFalse($wiredService->checkRendererDeployments()->areAllHealthy());
    }

    public function testAPodThatReachesEveryPeerOrHasNoPeerFieldsIsHealthy(): void
    {
        foreach ([$this->podHealth(2, 2), $this->podHealth(null, null), $this->podHealth(0, 0)] as $browserRendererHealth) {
            $wiredService = new WiredBrowserSessionsAdminService();
            $wiredService->scriptedRendererService->baseUrl = 'https://renderer.example.test';
            $wiredService->scriptedRendererService->healthByBaseUrl['https://renderer.example.test'] = $browserRendererHealth;
            $deploymentChecks = $wiredService->checkRendererDeployments();
            self::assertSame([], $deploymentChecks->first()->problems);
            self::assertTrue($deploymentChecks->areAllHealthy());
        }
    }

    public function testTheCheckCommandNamesTheAnsweringPod(): void
    {
        $browserCheckRenderer = new BrowserCheckRenderer();
        $browserRendererDeploymentCheck = new BrowserRendererDeploymentCheck();
        $browserRendererDeploymentCheck->deployment = 'stateless+sessions';
        $browserRendererDeploymentCheck->baseUrl = 'https://renderer.example.test';
        $browserRendererDeploymentCheck->health = $this->podHealth(2, 1);
        $browserRendererDeploymentCheck->health->isDraining = true;

        $row = $browserCheckRenderer->buildDeploymentCheckRow($browserRendererDeploymentCheck);
        self::assertSame('0f1e2d3c4b5a6978', $row->podIncarnation);
        self::assertTrue($row->draining);
        self::assertSame(2, $row->peersSeen);
        self::assertSame(1, $row->peersReachable);

        $podLine = (string)$browserCheckRenderer->buildPodLine($browserRendererDeploymentCheck);
        self::assertStringContainsString('answered by pod 0f1e2d3c4b5a6978 (draining), reaches 1 of 2 peers', $podLine);
        self::assertStringContainsString('a random pod answers', $podLine);
    }

    public function testTheCheckCommandWithoutPodFieldsShowsNoPodLine(): void
    {
        $browserCheckRenderer = new BrowserCheckRenderer();
        $browserRendererDeploymentCheck = new BrowserRendererDeploymentCheck();
        $browserRendererDeploymentCheck->deployment = 'sessions';
        $browserRendererDeploymentCheck->health = new BrowserRendererHealth();

        $row = $browserCheckRenderer->buildDeploymentCheckRow($browserRendererDeploymentCheck);
        self::assertNull($row->podIncarnation);
        self::assertNull($row->draining);
        self::assertNull($row->peersSeen);
        self::assertNull($row->peersReachable);
        self::assertNull($browserCheckRenderer->buildPodLine($browserRendererDeploymentCheck));

        $browserRendererDeploymentCheck->health = null;
        self::assertNull($browserCheckRenderer->buildPodLine($browserRendererDeploymentCheck));
    }

    public function testA429AndBusyAreBusy(): void
    {
        $tooManyAnswer = new BrowserSessionAnswer();
        $tooManyAnswer->httpStatusCode = 429;
        $tooManyAnswer->retryAfterSeconds = 60;
        self::assertTrue($tooManyAnswer->isBusy());

        $busyAnswer = new BrowserSessionAnswer();
        $busyAnswer->httpStatusCode = 200;
        $busyAnswer->reason = BrowserRendererContract::REASON_BUSY;
        self::assertTrue($busyAnswer->isBusy());

        $okAnswer = new BrowserSessionAnswer();
        $okAnswer->httpStatusCode = 200;
        $okAnswer->reason = BrowserRendererContract::REASON_OK;
        self::assertFalse($okAnswer->isBusy());

        $unavailableAnswer = new BrowserSessionAnswer();
        $unavailableAnswer->httpStatusCode = 503;
        self::assertFalse($unavailableAnswer->isBusy());
    }

    public function testA502AndA504AreForwardingFailures(): void
    {
        foreach ([502 => true, 504 => true, 500 => false, 503 => false, 429 => false, 200 => false] as $httpStatusCode => $isForwardingFailure) {
            $browserSessionAnswer = new BrowserSessionAnswer();
            $browserSessionAnswer->httpStatusCode = $httpStatusCode;
            self::assertSame($isForwardingFailure, $browserSessionAnswer->isForwardingFailure(), (string)$httpStatusCode);
        }
    }

    public function testASessionKeyOfAPodGoesThroughTheClientUnchanged(): void
    {
        $snapshotRequest = BrowserSessionRequest::forAction(BrowserRendererContract::SESSION_ACTION_SNAPSHOT, static::POD_SESSION_KEY);
        self::assertSame(static::POD_SESSION_KEY, (new PayloadExposingBrowserSessionAnswer())->findBodyOfPayload($snapshotRequest)['sessionKey']);

        $argusBrowserSessionAnswer = new ArgusBrowserSessionAnswer();
        $argusApiOperation = (new ReflectionClass(ArgusApiOperation::class))->newInstanceWithoutConstructor();
        $argusApiOperation->responseStatusCode = 200;
        $argusApiOperation->responseHeaders = [];
        $callResponseData = json_decode('{"status":200,"data":{"reason":"OK","sessionKey":"' . static::POD_SESSION_KEY . '","tab":"t1","finalUrl":"https://www.example.com/"}}');
        $argusBrowserSessionAnswer->handleLoadResponse($callResponseData, $argusApiOperation);
        self::assertSame(static::POD_SESSION_KEY, $argusBrowserSessionAnswer->sessionKey);

        $goneAnswer = new ArgusBrowserSessionAnswer();
        $goneData = json_decode('{"status":200,"data":{"reason":"SESSION_GONE","sessionKey":"' . static::POD_SESSION_KEY . '","cause":"podGone","message":"the pod that held the session is gone: navigate again"}}');
        $goneAnswer->handleLoadResponse($goneData, $argusApiOperation);
        self::assertSame(BrowserRendererContract::REASON_SESSION_GONE, $goneAnswer->reason);
        self::assertSame('podGone', $goneAnswer->sessionGoneCause);

        $browserSession = new BrowserSession();
        $browserSession->sessionKey = $argusBrowserSessionAnswer->sessionKey;
        self::assertLessThanOrEqual(128, strlen($browserSession->sessionKey), 'fits the stored column');
        self::assertSame(static::POD_SESSION_KEY, $browserSession->sessionKey);
    }

    protected function podHealth(?int $peersSeen, ?int $peersReachable): BrowserRendererHealth
    {
        $browserRendererHealth = new BrowserRendererHealth();
        $browserRendererHealth->status = 'ok';
        $browserRendererHealth->contractVersion = BrowserRendererContract::CONTRACT_VERSION;
        $browserRendererHealth->role = BrowserRendererContract::ROLE_SESSION;
        $browserRendererHealth->httpStatusCode = 200;
        $browserRendererHealth->podIncarnation = '0f1e2d3c4b5a6978';
        $browserRendererHealth->isDraining = false;
        $browserRendererHealth->peersSeen = $peersSeen;
        $browserRendererHealth->peersReachable = $peersReachable;
        return $browserRendererHealth;
    }
}
