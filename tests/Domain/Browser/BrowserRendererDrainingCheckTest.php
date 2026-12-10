<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser;

use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererDeploymentCheck;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererHealth;
use DDD\Domain\AI\Repo\Argus\Browser\Renderer\ArgusBrowserRendererHealth;
use DDD\Domain\AI\Services\Browser\BrowserRendererService;
use DDD\Symfony\Commands\Browser\BrowserCheckRenderer;
use DDD\Tests\Browser\Fakes\WiredBrowserSessionsAdminService;
use PHPUnit\Framework\TestCase;

/**
 * The deploy check during a rollout of several session pods: draining peers are a note, unreachable peers a problem
 * named by peer, an answer of a draining pod is asked again, and each failure keeps its own message (the contract
 * message only for a contract that does not fit).
 */
class BrowserRendererDrainingCheckTest extends TestCase
{
    public const string BASE_URL = 'https://renderer.example.test';

    public function testThePeerListsOfTheHealthAnswerAreRead(): void
    {
        $argusBrowserRendererHealth = new ArgusBrowserRendererHealth();
        $callResponseData = json_decode('{"status":"ok","contractVersion":"' . BrowserRendererContract::CONTRACT_VERSION . '","role":"session","pod":{"incarnation":"0f1e2d3c4b5a6978"},"draining":false,"peers":{"seen":3,"reachable":1,"drainingPeers":[{"incarnation":"1111111111111111","address":"10.0.0.3","ended":true}],"unreachablePeers":[{"incarnation":"2222222222222222","address":"10.0.0.4","code":"ETIMEDOUT"},{"incarnation":null,"address":"10.0.0.5","code":"ECONNREFUSED"},{"address":7}]}}');
        $argusBrowserRendererHealth->handleLoadResponse($callResponseData);

        self::assertSame(['1111111111111111 (10.0.0.3, ended)'], $argusBrowserRendererHealth->drainingPeers);
        self::assertSame(['2222222222222222 (10.0.0.4, ETIMEDOUT)', '10.0.0.5 (ECONNREFUSED)'], $argusBrowserRendererHealth->unreachablePeers);
        self::assertSame(2, $argusBrowserRendererHealth->countUnreachablePeers());
        self::assertTrue($argusBrowserRendererHealth->missesPeers());
        self::assertTrue($argusBrowserRendererHealth->hasDrainingPeers());
    }

    public function testARendererWithoutThePeerListsCountsNoPeerAsDraining(): void
    {
        $argusBrowserRendererHealth = new ArgusBrowserRendererHealth();
        $callResponseData = json_decode('{"status":"ok","role":"session","peers":{"seen":2,"reachable":1}}');
        $argusBrowserRendererHealth->handleLoadResponse($callResponseData);

        self::assertNull($argusBrowserRendererHealth->drainingPeers);
        self::assertNull($argusBrowserRendererHealth->unreachablePeers);
        self::assertFalse($argusBrowserRendererHealth->hasDrainingPeers());
        self::assertSame(1, $argusBrowserRendererHealth->countUnreachablePeers());
        self::assertTrue($argusBrowserRendererHealth->missesPeers());
    }

    public function testADrainingPeerIsANoteNotAProblem(): void
    {
        $browserRendererHealth = $this->podHealth(2, 1);
        $browserRendererHealth->drainingPeers = ['1111111111111111 (10.0.0.3, ended)'];
        $browserRendererHealth->unreachablePeers = [];
        $wiredService = $this->wiredServiceAnswering([$browserRendererHealth]);

        $deploymentChecks = $wiredService->checkRendererDeployments();
        $deploymentCheck = $deploymentChecks->first();

        self::assertSame([], $deploymentCheck->problems);
        self::assertTrue($deploymentChecks->areAllHealthy());
        self::assertSame('reaches 1 of 1 live peers; draining (not counted): 1111111111111111 (10.0.0.3, ended)', $deploymentCheck->note);
        $podLine = (string)(new BrowserCheckRenderer())->buildPodLine($deploymentCheck);
        self::assertStringContainsString('reaches 1 of 1 live peers, 1 draining (not counted)', $podLine);
    }

    public function testAnUnreachablePeerIsNamedAndTheFailureNamesNoContract(): void
    {
        $browserRendererHealth = $this->podHealth(2, 1);
        $browserRendererHealth->drainingPeers = [];
        $browserRendererHealth->unreachablePeers = ['2222222222222222 (10.0.0.4, ETIMEDOUT)'];
        $wiredService = $this->wiredServiceAnswering([$browserRendererHealth]);

        $deploymentCheck = $wiredService->checkRendererDeployments()->first();

        self::assertSame(['the answering pod reaches 1 of 2 live peers; unreachable: 2222222222222222 (10.0.0.4, ETIMEDOUT) (NetworkPolicy or token on the peer port, or a pod is starting)'], $deploymentCheck->problems);
        self::assertFalse($deploymentCheck->hasContractMismatch());
        $failureLines = (new BrowserCheckRenderer())->buildFailureLines([$deploymentCheck]);
        self::assertSame([
            'The browser renderer check failed:',
            '- stateless+sessions: the answering pod reaches 1 of 2 live peers; unreachable: 2222222222222222 (10.0.0.4, ETIMEDOUT) (NetworkPolicy or token on the peer port, or a pod is starting)',
        ], $failureLines);
        self::assertStringNotContainsString('contract', implode("\n", $failureLines));
    }

    public function testUnreachableAndDrainingPeersKeepTheirNumbersApart(): void
    {
        // the answering pod asked 4: one serving, one draining that answered, one that ended after its drain, one lost
        $browserRendererHealth = $this->podHealth(4, 2);
        $browserRendererHealth->drainingPeers = ['1111111111111111 (10.0.0.3)', '3333333333333333 (10.0.0.5, ended)'];
        $browserRendererHealth->unreachablePeers = ['2222222222222222 (10.0.0.4, HTTP_401)'];
        $wiredService = $this->wiredServiceAnswering([$browserRendererHealth]);

        $deploymentCheck = $wiredService->checkRendererDeployments()->first();

        self::assertSame(2, $browserRendererHealth->countLivePeersSeen());
        self::assertSame(1, $browserRendererHealth->countLivePeersReachable());
        self::assertSame(['the answering pod reaches 1 of 2 live peers; unreachable: 2222222222222222 (10.0.0.4, HTTP_401) (NetworkPolicy or token on the peer port, or a pod is starting); draining (not counted): 1111111111111111 (10.0.0.3), 3333333333333333 (10.0.0.5, ended)'], $deploymentCheck->problems);
        self::assertNull($deploymentCheck->note, 'the draining peers are named in the problem, not twice');

        $olderRendererHealth = $this->podHealth(2, 1);
        self::assertSame(2, $olderRendererHealth->countLivePeersSeen());
        self::assertSame(1, $olderRendererHealth->countLivePeersReachable());
    }

    public function testEachFailureCauseHasItsOwnLine(): void
    {
        $notReadyHealth = $this->podHealth(null, null);
        $notReadyHealth->status = 'starting';
        $notReadyHealth->httpStatusCode = 503;
        $notReadyHealth->role = BrowserRendererContract::ROLE_STATELESS;
        $wiredService = $this->wiredServiceAnswering([$notReadyHealth]);

        $deploymentCheck = $wiredService->checkRendererDeployments()->first();
        $failureLines = (new BrowserCheckRenderer())->buildFailureLines([$deploymentCheck]);

        self::assertSame([
            'The browser renderer check failed:',
            '- stateless+sessions: not ready (HTTP 503, status starting)',
            '- stateless+sessions: role stateless answers no session routes (needs RENDER_ROLE=session or all)',
        ], $failureLines);

        $silentDeploymentCheck = new BrowserRendererDeploymentCheck();
        $silentDeploymentCheck->deployment = 'sessions';
        $silentDeploymentCheck->health = new BrowserRendererHealth();
        $silentDeploymentCheck->problems = ['no answer (unreachable)'];
        self::assertFalse($silentDeploymentCheck->hasContractMismatch(), 'no answer is no contract mismatch');
    }

    public function testAContractMismatchNamesTheAnsweredVersionAndTheRange(): void
    {
        $browserRendererHealth = $this->podHealth(null, null);
        $browserRendererHealth->contractVersion = static::contractVersionOfTheNextMajor();
        $wiredService = $this->wiredServiceAnswering([$browserRendererHealth]);

        $deploymentCheck = $wiredService->checkRendererDeployments()->first();

        self::assertTrue($deploymentCheck->hasContractMismatch());
        self::assertSame(['contract ' . static::contractVersionOfTheNextMajor() . ' of the answering pod does not serve this package (package ' . BrowserRendererContract::CONTRACT_VERSION . ' needs ' . BrowserRendererContract::MINIMUM_CONTRACT_VERSION . ' or newer within the major)'], $deploymentCheck->problems);
        $failureLines = (new BrowserCheckRenderer())->buildFailureLines([$deploymentCheck]);
        self::assertContains('The renderer of stateless+sessions does not fit this package: it answers contract ' . static::contractVersionOfTheNextMajor() . ', this package (' . BrowserRendererContract::CONTRACT_VERSION . ') needs ' . BrowserRendererContract::MINIMUM_CONTRACT_VERSION . ' or newer within the major.', $failureLines);
    }

    public function testADrainingAnsweringPodIsAskedAgainAndAServingPodsAnswerCounts(): void
    {
        $drainingHealth = $this->podHealth(1, 0);
        $drainingHealth->isDraining = true;
        $drainingHealth->contractVersion = static::contractVersionOfTheNextMajor();
        $drainingHealth->podIncarnation = '1111111111111111';
        $servingHealth = $this->podHealth(1, 1);
        $wiredService = $this->wiredServiceAnswering([$drainingHealth, $servingHealth]);

        $deploymentCheck = $wiredService->checkRendererDeployments()->first();

        self::assertCount(2, $wiredService->scriptedRendererService->probedBaseUrls);
        self::assertSame($servingHealth, $deploymentCheck->health);
        self::assertSame([], $deploymentCheck->problems);
        self::assertNull($deploymentCheck->note);
    }

    public function testOnlyDrainingPodsAnsweringIsANoteAndTheirContractIsMarked(): void
    {
        $drainingAnswers = [];
        for ($answerNumber = 0; $answerNumber < BrowserRendererService::MAX_HEALTH_PROBES_FOR_A_SERVING_POD + 1; $answerNumber++) {
            $drainingHealth = $this->podHealth(1, 1);
            $drainingHealth->isDraining = true;
            $drainingAnswers[] = $drainingHealth;
        }
        $wiredService = $this->wiredServiceAnswering($drainingAnswers);

        $deploymentCheck = $wiredService->checkRendererDeployments()->first();

        self::assertCount(BrowserRendererService::MAX_HEALTH_PROBES_FOR_A_SERVING_POD, $wiredService->scriptedRendererService->probedBaseUrls);
        self::assertSame([], $deploymentCheck->problems, 'a draining pod with a fitting contract is no problem');
        self::assertStringContainsString('only draining pods answered (3 tries)', (string)$deploymentCheck->note);

        $wiredService = $this->wiredServiceAnswering(array_map(static function (BrowserRendererHealth $browserRendererHealth): BrowserRendererHealth {
            $browserRendererHealth->contractVersion = static::contractVersionOfTheNextMajor();
            return $browserRendererHealth;
        }, $drainingAnswers));
        $deploymentCheck = $wiredService->checkRendererDeployments()->first();
        self::assertStringContainsString('the pod drains: likely the previous release, run again after the rollout', $deploymentCheck->problems[0]);
    }

    public function testTheJsonRowCarriesThePeerListsAndTheContractFlag(): void
    {
        $browserRendererDeploymentCheck = new BrowserRendererDeploymentCheck();
        $browserRendererDeploymentCheck->deployment = 'sessions';
        $browserRendererDeploymentCheck->health = $this->podHealth(2, 2);
        $browserRendererDeploymentCheck->health->drainingPeers = ['1111111111111111 (10.0.0.3)'];
        $browserRendererDeploymentCheck->health->unreachablePeers = [];

        $row = (new BrowserCheckRenderer())->buildDeploymentCheckRow($browserRendererDeploymentCheck);

        self::assertSame(['1111111111111111 (10.0.0.3)'], $row->drainingPeers);
        self::assertSame([], $row->unreachablePeers);
        self::assertFalse($row->contractMismatch);
    }

    /**
     * @param BrowserRendererHealth[] $healthAnswers
     */
    protected function wiredServiceAnswering(array $healthAnswers): WiredBrowserSessionsAdminService
    {
        $wiredService = new WiredBrowserSessionsAdminService();
        $wiredService->scriptedRendererService->baseUrl = static::BASE_URL;
        $wiredService->scriptedRendererService->healthAnswerQueueByBaseUrl[static::BASE_URL] = $healthAnswers;
        return $wiredService;
    }

    /** A contract no release of this package serves: the major after its own */
    protected static function contractVersionOfTheNextMajor(): string
    {
        return ((int)explode('.', BrowserRendererContract::CONTRACT_VERSION)[0] + 1) . '.0.0';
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
