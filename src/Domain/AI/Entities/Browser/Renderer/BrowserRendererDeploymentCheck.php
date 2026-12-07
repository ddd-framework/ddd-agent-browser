<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Renderer;

use DDD\Domain\Base\Entities\ValueObject;

/** The result of checking one renderer deployment against this package (app:agent-browser:check-renderer) */
class BrowserRendererDeploymentCheck extends ValueObject
{
    /** @var string|null `stateless`, `sessions`, `stateless+sessions` or `pageScreenshots` (the application's own screenshot call) */
    public ?string $deployment = null;

    public ?string $baseUrl = null;

    public ?BrowserRendererHealth $health = null;

    /**
     * @var string|null A remark that is no problem: the application's own screenshot call (not probed), draining peers
     *   during a rollout, an answer of a draining pod; several remarks joined by `; `
     */
    public ?string $note = null;

    /** @var string[] What does not fit; empty = the deployment serves this package */
    public array $problems = [];

    /** Appends a remark to {@see $note} */
    public function addNote(string $note): void
    {
        $this->note = $this->note === null ? $note : $this->note . '; ' . $note;
    }

    /** The answering renderer named a contract version this package does not work with (or none) */
    public function hasContractMismatch(): bool
    {
        return $this->health?->httpStatusCode !== null
            && !BrowserRendererContract::isCompatibleContractVersion($this->health->contractVersion);
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)$this->deployment);
    }
}
