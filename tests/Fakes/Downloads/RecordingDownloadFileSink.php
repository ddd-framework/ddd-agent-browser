<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Downloads;

use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFilesToStore;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileToStore;
use DDD\Domain\AI\Entities\Browser\Files\BrowserStoredFile;
use DDD\Domain\AI\Entities\Browser\Files\BrowserStoredFiles;
use DDD\Domain\AI\Services\Browser\BrowserFileSink;

/** A sink that keeps every stored file's bytes by path and answers the hashes it was told it holds */
class RecordingDownloadFileSink implements BrowserFileSink
{
    /** @var array<string, string> Bytes by stored path */
    public array $storedBytesByPath = [];

    /** @var array<string, BrowserFileToStore> The handed files by stored path */
    public array $storedFilesByPath = [];

    /** @var array<string, string> Path by SHA-256 the drive holds before the job */
    public array $knownPathsBySha256 = [];

    /** @var string[] File names the sink quarantines (a virus find) */
    public array $quarantinedFileNames = [];

    /** @var string[] File names whose scan the drive has not decided when they are stored */
    public array $scanPendingFileNames = [];

    /** @var array<string, string> The state a later state check answers, by stored path (`stored`, `quarantined`) */
    public array $laterStatesByPath = [];

    /** @var array<string, string> The name the sink keeps a file under, by the name it was handed (a drive that renames a taken name) */
    public array $renamedFileNames = [];

    /** @var bool Whether the sink names a drive reference (`drive/<n>`) for each stored file, as a drive with ids does */
    public bool $namesReferences = false;

    /** @var int The id of the next reference it names */
    public int $nextReferenceId = 801;

    /** @var int How often findStoredFiles was asked */
    public int $lookupCount = 0;

    public function storeFile(BrowserFileToStore $browserFileToStore, BrowserFileSinkContext $browserFileSinkContext): BrowserStoredFile
    {
        $path = rtrim((string)$browserFileToStore->targetFolder, '/') . '/' . ($this->renamedFileNames[(string)$browserFileToStore->fileName] ?? $browserFileToStore->fileName);
        if (in_array($browserFileToStore->fileName, $this->quarantinedFileNames, true)) {
            return BrowserStoredFile::refused('the malware scan found Eicar-Test-Signature', BrowserStoredFile::STATE_QUARANTINED);
        }
        $this->storedBytesByPath[$path] = $browserFileToStore->getBytes();
        $this->storedFilesByPath[$path] = $browserFileToStore;
        $browserStoredFile = new BrowserStoredFile();
        $browserStoredFile->path = $path;
        $browserStoredFile->state = in_array($browserFileToStore->fileName, $this->scanPendingFileNames, true) ? BrowserStoredFile::STATE_SCAN_PENDING : BrowserStoredFile::STATE_STORED;
        $browserStoredFile->contentType = $browserFileToStore->contentType;
        $browserStoredFile->sizeBytes = $browserFileToStore->getSizeBytes();
        $browserStoredFile->sha256 = $browserFileToStore->getOrComputeSha256();
        $browserStoredFile->reference = $this->namesReferences ? 'drive/' . $this->nextReferenceId++ : null;
        return $browserStoredFile;
    }

    public function findStoredFiles(BrowserFilesToStore $browserFilesToStore, BrowserFileSinkContext $browserFileSinkContext): BrowserStoredFiles
    {
        $this->lookupCount++;
        $browserStoredFiles = new BrowserStoredFiles();
        foreach ($browserFilesToStore->getElements() as $browserFileToStore) {
            $knownPath = $this->knownPathsBySha256[(string)$browserFileToStore->sha256] ?? null;
            if ($knownPath === null) {
                continue;
            }
            $browserStoredFile = new BrowserStoredFile();
            $browserStoredFile->path = $knownPath;
            $browserStoredFile->sha256 = $browserFileToStore->sha256;
            $browserStoredFile->state = BrowserStoredFile::STATE_STORED;
            $browserStoredFiles->add($browserStoredFile);
        }
        return $browserStoredFiles;
    }

    public function findFileStates(BrowserStoredFiles $browserStoredFiles, BrowserFileSinkContext $browserFileSinkContext): BrowserStoredFiles
    {
        $currentStates = new BrowserStoredFiles();
        foreach ($browserStoredFiles->getElements() as $browserStoredFile) {
            $laterState = $this->laterStatesByPath[(string)$browserStoredFile->path] ?? null;
            if ($laterState === null) {
                continue;
            }
            $currentState = match ($laterState) {
                BrowserStoredFile::STATE_STORED => new BrowserStoredFile(),
                BrowserStoredFile::STATE_LOCKED => BrowserStoredFile::refused('stored but locked: too large for the malware scan (limit 256 MB, file 1 GB); nobody can read it until a scan with a higher limit releases it', $laterState),
                default => BrowserStoredFile::refused('quarantined: the malware scan found Eicar-Test-Signature', $laterState),
            };
            $currentState->path = $browserStoredFile->path;
            $currentState->state = $laterState;
            $currentStates->add($currentState);
        }
        return $currentStates;
    }
}
