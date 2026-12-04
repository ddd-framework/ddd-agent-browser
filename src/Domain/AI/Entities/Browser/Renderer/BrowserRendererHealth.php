<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Renderer;

use DDD\Domain\Base\Entities\ValueObject;

/** The answer of the renderer's `GET /healthz` */
class BrowserRendererHealth extends ValueObject
{
    /** @var string|null `ok` once Chrome runs, `starting` before (HTTP 503) */
    public ?string $status = null;

    /** @var string|null The renderer's contract version (its package version) */
    public ?string $contractVersion = null;

    /** @var string|null The Chrome version the image runs */
    public ?string $chromeVersion = null;

    /** @var string|null `stateless`, `session` or `all`: session routes exist only in `session` and `all` */
    public ?string $role = null;

    /** @var string[] What the renderer serves beyond the base contract (`pageCapture`, `fileFetch`) */
    public array $features = [];

    /** @var string|null `pod.incarnation`: the answering process (16 hex, new at every start; the first part of its session keys) */
    public ?string $podIncarnation = null;

    /** @var bool|null `draining`: the answering pod drains after SIGTERM (serves its sessions, takes no new ones) */
    public ?bool $isDraining = null;

    /**
     * @var int|null `peers.seen`: the peer addresses the answering pod's last round asked (only in peer mode); until
     *   its next round (10 s) it may still count a pod that has just ended
     */
    public ?int $peersSeen = null;

    /** @var int|null `peers.reachable`: of those, the peers that answered `/peer/state` validly in its last round */
    public ?int $peersReachable = null;

    /** @var int|null The HTTP status of the answer; null when nothing answered */
    public ?int $httpStatusCode = null;

    /** @var string|null Why the probe failed (transport, unreadable answer) */
    public ?string $failureReason = null;

    public function isReady(): bool
    {
        return $this->status === 'ok' && $this->httpStatusCode === 200;
    }

    public function hasFeature(string $feature): bool
    {
        return in_array($feature, $this->features, true);
    }

    /** The answering pod asked peers it could not reach on the peer port (a NetworkPolicy, the peer token, or a pod is starting) */
    public function missesPeers(): bool
    {
        return $this->peersSeen !== null && $this->peersReachable !== null && $this->peersReachable < $this->peersSeen;
    }

    public function servesSessions(): bool
    {
        return in_array($this->role, [BrowserRendererContract::ROLE_SESSION, BrowserRendererContract::ROLE_ALL], true);
    }
}
