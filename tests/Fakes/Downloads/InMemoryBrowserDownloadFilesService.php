<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Downloads;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFiles;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadFilesService;

/** The file rows of the job tests, without a database */
class InMemoryBrowserDownloadFilesService extends BrowserDownloadFilesService
{
    public function __construct(public InMemoryBrowserDownloadRows $rows)
    {
    }

    public function findOpenFiles(int $browserDownloadId, ?int $browserDownloadPageId, int $limit): BrowserDownloadFiles
    {
        $openFiles = [];
        foreach ($this->rows->files as $browserDownloadFile) {
            if ((int)$browserDownloadFile->browserDownloadId === $browserDownloadId && $browserDownloadFile->isOpen()
                && ($browserDownloadPageId === null ? $browserDownloadFile->browserDownloadPageId === null : (int)$browserDownloadFile->browserDownloadPageId === $browserDownloadPageId)
            ) {
                $openFiles[] = $browserDownloadFile;
            }
        }
        usort($openFiles, [static::class, 'compareHeldThenId']);
        $browserDownloadFiles = new BrowserDownloadFiles();
        foreach (array_slice($openFiles, 0, max(1, $limit)) as $browserDownloadFile) {
            $browserDownloadFiles->add($browserDownloadFile);
        }
        return $browserDownloadFiles;
    }

    public static function compareHeldThenId(BrowserDownloadFile $firstFile, BrowserDownloadFile $secondFile): int
    {
        return [(int)!$firstFile->isHeld, (int)$firstFile->id] <=> [(int)!$secondFile->isHeld, (int)$secondFile->id];
    }

    public function findFiles(int $browserDownloadId, ?int $browserDownloadPageId = null, ?int $limit = null): BrowserDownloadFiles
    {
        $browserDownloadFiles = new BrowserDownloadFiles();
        foreach ($this->rows->files as $browserDownloadFile) {
            if ((int)$browserDownloadFile->browserDownloadId === $browserDownloadId
                && ($browserDownloadPageId === null || (int)$browserDownloadFile->browserDownloadPageId === $browserDownloadPageId)
            ) {
                $browserDownloadFiles->add($browserDownloadFile);
            }
        }
        return $browserDownloadFiles;
    }

    public function findFilesOfPagesWithRoles(int $browserDownloadId, array $browserDownloadPageIds, array $roles): BrowserDownloadFiles
    {
        $browserDownloadFiles = new BrowserDownloadFiles();
        foreach ($this->rows->files as $browserDownloadFile) {
            if ((int)$browserDownloadFile->browserDownloadId === $browserDownloadId
                && in_array((int)$browserDownloadFile->browserDownloadPageId, $browserDownloadPageIds, true)
                && in_array($browserDownloadFile->role, $roles, true)
            ) {
                $browserDownloadFiles->add($browserDownloadFile);
            }
        }
        return $browserDownloadFiles;
    }

    public function findStoredFileBySha256(int $browserDownloadId, string $sha256, int $exceptFileId = 0): ?BrowserDownloadFile
    {
        foreach ($this->rows->files as $browserDownloadFile) {
            if ((int)$browserDownloadFile->browserDownloadId === $browserDownloadId && $browserDownloadFile->sha256 === $sha256
                && in_array($browserDownloadFile->state, BrowserDownloadFile::STORED_STATES, true) && (int)$browserDownloadFile->id !== $exceptFileId
            ) {
                return $browserDownloadFile;
            }
        }
        return null;
    }

    public function findStoredFileBySourceUrl(int $browserDownloadId, string $sourceUrl): ?BrowserDownloadFile
    {
        foreach ($this->rows->files as $browserDownloadFile) {
            if ((int)$browserDownloadFile->browserDownloadId === $browserDownloadId && $browserDownloadFile->sourceUrl === $sourceUrl
                && in_array($browserDownloadFile->state, BrowserDownloadFile::STORED_STATES, true)
            ) {
                return $browserDownloadFile;
            }
        }
        return null;
    }

    public function countFiles(int $browserDownloadId, array $states = []): int
    {
        $count = 0;
        foreach ($this->rows->files as $browserDownloadFile) {
            if ((int)$browserDownloadFile->browserDownloadId === $browserDownloadId && ($states === [] || in_array($browserDownloadFile->state, $states, true))) {
                $count++;
            }
        }
        return $count;
    }

    public function sumStoredBytes(int $browserDownloadId): int
    {
        $bytes = 0;
        foreach ($this->rows->files as $browserDownloadFile) {
            if ((int)$browserDownloadFile->browserDownloadId === $browserDownloadId && in_array($browserDownloadFile->state, BrowserDownloadFile::STORED_STATES, true)) {
                $bytes += (int)$browserDownloadFile->sizeBytes;
            }
        }
        return $bytes;
    }

    public function findFilesInState(int $browserDownloadId, string $state, int $limit): BrowserDownloadFiles
    {
        $browserDownloadFiles = new BrowserDownloadFiles();
        foreach ($this->rows->files as $browserDownloadFile) {
            if ((int)$browserDownloadFile->browserDownloadId === $browserDownloadId && $browserDownloadFile->state === $state && $browserDownloadFiles->count() < $limit) {
                $browserDownloadFiles->add($browserDownloadFile);
            }
        }
        return $browserDownloadFiles;
    }

    public function saveFile(BrowserDownloadFile $browserDownloadFile): BrowserDownloadFile
    {
        $browserDownloadFile->id ??= $this->rows->nextId();
        $this->rows->files[(int)$browserDownloadFile->id] = $browserDownloadFile;
        return $browserDownloadFile;
    }
}
