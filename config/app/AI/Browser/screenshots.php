<?php

declare(strict_types=1);

/**
 * Agent browser module: the page tool `getWebPageAsScreenshot` (`Agent.Web.Pages`).
 *
 * A config file replaces the module's default file as a whole: keep every key.
 */
return [
    // while the picture budget holds less than two parts: refuse the next part until the model wrote about the previous
    // one (true), or render it and append a short reminder to describe the earlier part(s) (false)
    'requireDescriptionBeforeNextPart' => false,
];
