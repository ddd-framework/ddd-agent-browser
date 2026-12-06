<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Downloads;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The saved pages of a download job an answer lists, in the order they were found, at most
 * {@see \DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadAnswersService::LISTED_SAVED_PAGES}; loaded once per
 * answer and shared by its text and its structured facts
 *
 * @property BrowserDownloadSavedPage[] $elements
 * @method BrowserDownloadSavedPage[] getElements()
 * @method BrowserDownloadSavedPage|null first()
 */
class BrowserDownloadSavedPages extends ObjectSet
{
    /** @var bool The job has further saved pages beyond the listed ones */
    public bool $hasMorePages = false;

    /** @return string[] The page folders, in order */
    public function getFolderPaths(): array
    {
        return array_values(array_map(static fn (BrowserDownloadSavedPage $browserDownloadSavedPage): string => (string)$browserDownloadSavedPage->folderPath, $this->getElements()));
    }

    /**
     * @return string[] The manifests the drive holds, in the order of {@see getFolderPaths()}; a page whose manifest the
     *         drive refused has none (its folder is listed, its manifest not)
     */
    public function getManifestPaths(): array
    {
        $manifestPaths = [];
        foreach ($this->getElements() as $browserDownloadSavedPage) {
            if ($browserDownloadSavedPage->manifestPath !== null) {
                $manifestPaths[] = $browserDownloadSavedPage->manifestPath;
            }
        }
        return $manifestPaths;
    }
}
