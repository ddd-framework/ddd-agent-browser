<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Repo\Argus\Browser\Renderer;

use DDD\Domain\Base\Repo\Argus\Attributes\ArgusLoad;
use DDD\Domain\Base\Repo\Argus\Traits\ArgusTrait;
use DDD\Domain\Base\Repo\Argus\Utils\ArgusApiOperation;
use DDD\Domain\Base\Repo\Argus\Utils\ArgusCache;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserSessionLimits;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererHealth;

/**
 * Probes a renderer deployment's `GET /healthz` (no auth). 200 `{status: ok, contractVersion, chromeVersion, role}`, or
 * 503 `{status: starting, contractVersion, role}` while Chrome starts. Read tolerantly beside them: `pod.incarnation`,
 * `draining` and `peers {seen, reachable, drainingPeers, unreachablePeers}` of a session pod (null when the renderer does not send them). Never throws.
 */
#[ArgusLoad(loadEndpoint: 'GET:/healthz', cacheLevel: ArgusCache::CACHELEVEL_NONE, timeout: 10)]
class ArgusBrowserRendererHealth extends BrowserRendererHealth
{
    use ArgusTrait;

    /** @var array<string, string> Headers of a gateway in front of the renderer */
    protected array $extraHeaders = [];

    /**
     * @param string $baseUrl absolute base URL of the deployment
     * @param int $timeoutSeconds
     * @param array<string, string> $extraHeaders headers of a gateway in front of the renderer
     * @return void
     */
    public function probe(string $baseUrl, int $timeoutSeconds, array $extraHeaders = []): void
    {
        $this->extraHeaders = $extraHeaders;
        $argusSettings = $this->getArgusSettings();
        $argusSettings->argusLoad->loadEndpoint = 'GET:' . rtrim($baseUrl, '/') . BrowserRendererContract::ROUTE_HEALTH;
        $argusSettings->argusLoad->timeout = (float)$timeoutSeconds;
        $argusSettings->keepFulfilledCallsWhenOneIsRejected = true;
        $this->argusLoad(useArgusEntityCache: false, useApiACallCache: false);
        if ($this->httpStatusCode === null && $this->failureReason === null) {
            $this->failureReason = 'the renderer did not answer';
        }
    }

    protected function getLoadPayload(): ?array
    {
        $loadPayload = [ArgusApiOperation::EXTERNAL_CALL => true];
        if ($this->extraHeaders !== []) {
            $loadPayload['headers'] = $this->extraHeaders;
        }
        return $loadPayload;
    }

    public function handleLoadResponse(
        mixed &$callResponseData = null,
        ?ArgusApiOperation &$apiOperation = null
    ): void {
        $this->httpStatusCode = $apiOperation?->responseStatusCode;
        if (!is_object($callResponseData)) {
            $this->failureReason = $apiOperation?->rejectionReason ?? 'no readable answer';
            $this->postProcessLoadResponse($callResponseData, false, cacheFailure: false);
            return;
        }
        $this->httpStatusCode ??= is_numeric($callResponseData->status ?? null) ? (int)$callResponseData->status : 200;
        $this->status = is_scalar($callResponseData->status ?? null) ? (string)$callResponseData->status : null;
        $this->contractVersion = is_scalar($callResponseData->contractVersion ?? null) ? (string)$callResponseData->contractVersion : null;
        $this->chromeVersion = is_scalar($callResponseData->chromeVersion ?? null) ? (string)$callResponseData->chromeVersion : null;
        $this->role = is_scalar($callResponseData->role ?? null) ? (string)$callResponseData->role : null;
        $this->features = [];
        foreach (is_array($callResponseData->features ?? null) ? $callResponseData->features : [] as $feature) {
            if (is_string($feature) && $feature !== '') {
                $this->features[] = $feature;
            }
        }
        $this->limits = BrowserSessionLimits::fromRendererData($callResponseData->limits ?? null);
        // the pod fields of a renderer with several session pods; a renderer without them leaves them null
        $podData = is_object($callResponseData->pod ?? null) ? $callResponseData->pod : null;
        $podIncarnation = $podData?->incarnation ?? null;
        $this->podIncarnation = is_string($podIncarnation) && $podIncarnation !== '' ? $podIncarnation : null;
        $this->isDraining = is_bool($callResponseData->draining ?? null) ? $callResponseData->draining : null;
        $peersData = is_object($callResponseData->peers ?? null) ? $callResponseData->peers : null;
        $this->peersSeen = is_int($peersData?->seen ?? null) ? $peersData->seen : null;
        $this->peersReachable = is_int($peersData?->reachable ?? null) ? $peersData->reachable : null;
        $this->drainingPeers = $this->readPeerNames($peersData?->drainingPeers ?? null, true);
        $this->unreachablePeers = $this->readPeerNames($peersData?->unreachablePeers ?? null, false);
        $this->postProcessLoadResponse($callResponseData, true);
    }

    /**
     * The names of a peer list of `/healthz` (`peers.drainingPeers`, `peers.unreachablePeers`); null when the
     * renderer does not send the list (a missing list is no draining peer). An entry without a string address is left
     * out.
     * @param mixed $peerEntries
     * @param bool $isDrainingList
     * @return string[]|null
     */
    public function readPeerNames(mixed $peerEntries, bool $isDrainingList): ?array
    {
        if (!is_array($peerEntries)) {
            return null;
        }
        $peerNames = [];
        foreach ($peerEntries as $peerEntry) {
            $address = is_object($peerEntry) && is_string($peerEntry->address ?? null) ? $peerEntry->address : null;
            if ($address === null || $address === '') {
                continue;
            }
            $peerIncarnation = is_string($peerEntry->incarnation ?? null) && $peerEntry->incarnation !== '' ? $peerEntry->incarnation : null;
            $peerDetails = $peerIncarnation !== null ? [$address] : [];
            if ($isDrainingList && ($peerEntry->ended ?? null) === true) {
                $peerDetails[] = 'ended';
            }
            if (!$isDrainingList && is_string($peerEntry->code ?? null) && $peerEntry->code !== '') {
                $peerDetails[] = $peerEntry->code;
            }
            $peerNames[] = ($peerIncarnation ?? $address) . ($peerDetails !== [] ? ' (' . implode(', ', $peerDetails) . ')' : '');
        }
        return $peerNames;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
