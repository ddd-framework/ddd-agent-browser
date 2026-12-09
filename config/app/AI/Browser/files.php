<?php

declare(strict_types=1);

/**
 * Browser module: files that leave the browser (exported assets, design token files). They go only through
 * the host's file sink (a service implementing DDD\Domain\AI\Services\Browser\Files\BrowserFileSink); without one the
 * tools that write files are not offered.
 *
 * A config file replaces the module's default file as a whole: keep every key.
 */
return [
    // bytes one file of the page may have: sent as `maxFileBytes` with the asset export, the page capture, saveAssets and
    // the logo (the renderer caps it at its own limit and refuses more)
    'maxFileBytes' => 26214400,
    // assets one browserExportAssets call stores at most
    'maxAssetsPerExport' => 20,
];
