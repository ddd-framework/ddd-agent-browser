<?php

declare(strict_types=1);

/**
 * Raw sink calls of this module that are fine, each with its reason (Core skill ddd-untrusted-input-specialist).
 * Checked by tests/UntrustedSinkScanTest.php. Pages are rendered by the browser renderer (a separate service), images
 * go through RasterImageDecoder, foreign file bytes go to the host's file sink.
 */
return [
    [
        'file' => 'src/Domain/AI/Services/Browser/BrowserRendererService.php',
        'sink' => 'http-client',
        'reason' => 'fetchToFile() streams from the own browser renderer (its configured base URL, never a model-written address): the renderer fetches the public URL through its address guard on every hop; curl writes the body straight into a local file at constant memory',
    ],
];
