<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Sessions\Answers;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The limits a session works under, as the renderer names them in the answer that opened it (`limits` of `open` and of
 * a `navigate` without key) and in `/healthz`: what it accepts per typed text, per file and per click download. Null
 * fields: the renderer does not name them (older than the web tooling routes).
 */
class BrowserSessionLimits extends ValueObject
{
    /** @var int|null `maxTypedChars`: characters one typed text may have (`RENDER_MAX_TYPED_CHARS`) */
    public ?int $maxTypedCharacters = null;

    /** @var int|null `assetMaxFileBytes`: bytes of one fetched file (`RENDER_ASSET_MAX_FILE_BYTES`) */
    public ?int $assetMaxFileBytes = null;

    /** @var int|null `captureStoreBytes`: bytes the session's capture store holds */
    public ?int $captureStoreBytes = null;

    /** @var bool|null `acceptClickDownloads`: whether the session stores click downloads */
    public ?bool $acceptsClickDownloads = null;

    /** @var int|null `maxDownloadBytes` of the session, or `downloadMaxBytes` of `/healthz`: bytes of one click download */
    public ?int $maxDownloadBytes = null;

    /** @var int|null `downloadSessionBytes`: bytes a session may download by clicks in all */
    public ?int $downloadSessionBytes = null;

    /** @var int|null `snapshotMaxChars`: the longest snapshot page (`RENDER_SNAPSHOT_MAX_CHARS`) */
    public ?int $snapshotMaxCharacters = null;

    /** @var bool|null `allowFileUploads`: whether the session fills file choosers */
    public ?bool $allowsFileUploads = null;

    /** @var int|null `uploadMaxBytes`: bytes of one upload (`RENDER_UPLOAD_MAX_BYTES`) */
    public ?int $uploadMaxBytes = null;

    /** @var int|null `uploadMaxFilesPerClick`: files one click may choose */
    public ?int $uploadMaxFilesPerClick = null;

    /**
     * Reads the renderer's `limits` object; null when it is no object.
     * @param mixed $limitsData
     * @return static|null
     */
    public static function fromRendererData(mixed $limitsData): ?static
    {
        if (!is_object($limitsData)) {
            return null;
        }
        $browserSessionLimits = new static();
        $browserSessionLimits->maxTypedCharacters = static::readPositiveInteger($limitsData->maxTypedChars ?? null);
        $browserSessionLimits->assetMaxFileBytes = static::readPositiveInteger($limitsData->assetMaxFileBytes ?? null);
        $browserSessionLimits->captureStoreBytes = static::readPositiveInteger($limitsData->captureStoreBytes ?? null);
        $browserSessionLimits->acceptsClickDownloads = is_bool($limitsData->acceptClickDownloads ?? null) ? $limitsData->acceptClickDownloads : null;
        $browserSessionLimits->maxDownloadBytes = static::readPositiveInteger($limitsData->maxDownloadBytes ?? $limitsData->downloadMaxBytes ?? null);
        $browserSessionLimits->downloadSessionBytes = static::readPositiveInteger($limitsData->downloadSessionBytes ?? null);
        $browserSessionLimits->snapshotMaxCharacters = static::readPositiveInteger($limitsData->snapshotMaxChars ?? null);
        $browserSessionLimits->allowsFileUploads = is_bool($limitsData->allowFileUploads ?? null) ? $limitsData->allowFileUploads : null;
        $browserSessionLimits->uploadMaxBytes = static::readPositiveInteger($limitsData->uploadMaxBytes ?? null);
        $browserSessionLimits->uploadMaxFilesPerClick = static::readPositiveInteger($limitsData->uploadMaxFilesPerClick ?? null);
        return $browserSessionLimits;
    }

    protected static function readPositiveInteger(mixed $value): ?int
    {
        return is_numeric($value) && (int)$value > 0 ? (int)$value : null;
    }
}
