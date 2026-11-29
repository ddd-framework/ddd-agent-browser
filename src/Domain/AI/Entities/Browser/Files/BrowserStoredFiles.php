<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Files;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * Files the sink holds already, found by the SHA-256 of their bytes
 *
 * @property BrowserStoredFile[] $elements
 * @method BrowserStoredFile[] getElements()
 * @method BrowserStoredFile|null first()
 */
class BrowserStoredFiles extends ObjectSet
{
    public function findBySha256(string $sha256): ?BrowserStoredFile
    {
        foreach ($this->getElements() as $browserStoredFile) {
            if ($browserStoredFile->sha256 === $sha256 && $browserStoredFile->path !== null) {
                return $browserStoredFile;
            }
        }
        return null;
    }

    public function findByPath(string $path): ?BrowserStoredFile
    {
        foreach ($this->getElements() as $browserStoredFile) {
            if ($browserStoredFile->path === $path) {
                return $browserStoredFile;
            }
        }
        return null;
    }
}
