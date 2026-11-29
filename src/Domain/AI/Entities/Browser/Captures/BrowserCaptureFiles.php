<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Captures;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The files of a page capture
 *
 * @property BrowserCaptureFile[] $elements
 * @method BrowserCaptureFile[] getElements()
 * @method BrowserCaptureFile|null first()
 * @method BrowserCaptureFile|null getByUniqueKey(string $uniqueKey)
 */
class BrowserCaptureFiles extends ObjectSet
{
    public function findByFileId(string $fileId): ?BrowserCaptureFile
    {
        return $this->getByUniqueKey(BrowserCaptureFile::uniqueKeyStatic($fileId));
    }
}
