<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser;

use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFilesToStore;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileToStore;
use DDD\Domain\AI\Entities\Browser\Files\BrowserStoredFile;
use DDD\Domain\AI\Entities\Browser\Files\BrowserStoredFiles;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The host's intake for files that leave the browser (exported assets, design token files, downloaded pages and
 * files). It is the same intake an operator's upload goes through: type from the bytes (recorded, no gate), malware
 * scan; the file lands in the own drive as untrusted with its origin (source URL, fetch time) and is never run. The
 * sink refuses no file type: what the bytes are is recorded, delivery is always as an attachment. A virus find keeps
 * the file unreadable (`quarantined`). Without an implementation the tools that write files are not offered. One
 * implementation per host (autoconfigured, tag `browser.file_sink`; the first one wins).
 *
 * Target convention: a file names its folder in `targetFolder` — `<web root>/<domain>` for everything taken from one site,
 * with `assets/`, `files/…` and `pages/<slug>/` below it for downloads, or a folder of the own drive the operator named
 * — and its `fileName` (`design-tokens.json`, `logo.svg`, `logo-on-dark.svg`, `logo.png`, `logo-original.<ext>` (the
 * very file logo.png was rendered from, in its served format, only when larger), `logo.<ext>` (a declared logo), `stylesheet-NN-<name>.css`, `screenshot-viewport.png`, `screenshot-page-NN.jpg`, `font-<name>`, `manifest.json`,
 * `page.md`, `page.html`, `source.html`, `<name>-<sha8>.<ext>`). Store them side by side under these names:
 * design-tokens.json and the manifests refer to the files by name.
 */
#[AutoconfigureTag(self::TAG)]
interface BrowserFileSink
{
    public const string TAG = 'browser.file_sink';

    /**
     * Stores the file or refuses it; never throws for a refused file.
     * @param BrowserFileToStore $browserFileToStore
     * @param BrowserFileSinkContext $browserFileSinkContext
     * @return BrowserStoredFile
     */
    public function storeFile(BrowserFileToStore $browserFileToStore, BrowserFileSinkContext $browserFileSinkContext): BrowserStoredFile;

    /**
     * The files the context's drive holds already under the SHA-256 of the given files (`sha256` set), below the
     * given files' target folder; a file without a hit is not in the answer. Never throws: nothing found is empty.
     * @param BrowserFilesToStore $browserFilesToStore
     * @param BrowserFileSinkContext $browserFileSinkContext
     * @return BrowserStoredFiles each with `path`, `sha256`, `contentType`, `sizeBytes`
     */
    public function findStoredFiles(BrowserFilesToStore $browserFilesToStore, BrowserFileSinkContext $browserFileSinkContext): BrowserStoredFiles;

    /**
     * The current state of files the sink stored before (by `path`): `stored` once the scan released a file,
     * `scanPending` while it has not decided, `quarantined` after a virus find, `failed` (with the reason) when the
     * drive blocked the file or no longer holds it. Never throws: a file the sink cannot look up is not in the answer.
     * @param BrowserStoredFiles $browserStoredFiles each with `path`
     * @param BrowserFileSinkContext $browserFileSinkContext
     * @return BrowserStoredFiles each with `path`, `state` and, for quarantined or failed, `refusalReason`
     */
    public function findFileStates(BrowserStoredFiles $browserStoredFiles, BrowserFileSinkContext $browserFileSinkContext): BrowserStoredFiles;
}
