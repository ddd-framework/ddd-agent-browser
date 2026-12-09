<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Renderer;

use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserSessionLimits;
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

    /** @var BrowserSessionLimits|null `limits`: what the renderer accepts per typed text, file and click download (feature `requestCaps`) */
    public ?BrowserSessionLimits $limits = null;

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

    /**
     * @var string[]|null `peers.drainingPeers`: the peers that drain or shut down (a rollout, a scale-down), named
     *   `<incarnation> (<address>)`, `, ended` when the pod stopped answering after its drain; they never count against
     *   reachability. Null when the renderer does not send the list (before 0.9.5): no peer counts as draining then
     */
    public ?array $drainingPeers = null;

    /**
     * @var string[]|null `peers.unreachablePeers`: the peers that did not answer validly and do not drain, named
     *   `<incarnation or address> (<address>, <error code>)`. Null when the renderer does not send the list (before
     *   0.9.5): `peersSeen - peersReachable` counts as unreachable then
     */
    public ?array $unreachablePeers = null;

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

    /**
     * The answering pod asked peers it could not reach on the peer port (a NetworkPolicy, the peer token, or a pod is
     * starting). A draining peer never counts ({@see $drainingPeers}).
     */
    public function missesPeers(): bool
    {
        return ($this->countUnreachablePeers() ?? 0) > 0;
    }

    /**
     * How many peers the answering pod could not reach, draining ones left out: the renderer's list when it sends one,
     * else `peersSeen - peersReachable` (a renderer before 0.9.5, which names no draining peer). Null without peer counts.
     */
    public function countUnreachablePeers(): ?int
    {
        if ($this->unreachablePeers !== null) {
            return count($this->unreachablePeers);
        }
        if ($this->peersSeen === null || $this->peersReachable === null) {
            return null;
        }
        return max(0, $this->peersSeen - $this->peersReachable);
    }

    /**
     * The peers the answering pod's last round asked, draining ones left out (`peersSeen` minus the draining list; all
     * of them from a renderer before 0.9.5). Null without peer counts.
     */
    public function countLivePeersSeen(): ?int
    {
        if ($this->peersSeen === null) {
            return null;
        }
        return max(0, $this->peersSeen - count($this->drainingPeers ?? []));
    }

    /**
     * Of {@see countLivePeersSeen()}, the peers that answered: the live peers minus the unreachable ones
     * (`peersReachable` from a renderer before 0.9.5). Null without peer counts.
     */
    public function countLivePeersReachable(): ?int
    {
        if ($this->unreachablePeers === null || $this->drainingPeers === null) {
            return $this->peersReachable;
        }
        $livePeersSeen = $this->countLivePeersSeen();
        return $livePeersSeen === null ? null : max(0, $livePeersSeen - count($this->unreachablePeers));
    }

    /** The answering pod knows peers that drain or have just ended after their drain (a rollout): a note, no problem */
    public function hasDrainingPeers(): bool
    {
        return $this->drainingPeers !== null && $this->drainingPeers !== [];
    }

    public function servesSessions(): bool
    {
        return in_array($this->role, [BrowserRendererContract::ROLE_SESSION, BrowserRendererContract::ROLE_ALL], true);
    }
}
