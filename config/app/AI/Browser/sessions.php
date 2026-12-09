<?php

declare(strict_types=1);

/**
 * Browser module: interactive sessions (the agent drives one browser context per conversation).
 *
 * A config file replaces the module's default file as a whole: keep every key.
 */
return [
    // false: no session or design tool is offered and no session is opened
    'enabled' => false,
    // characters one typed text may have (the renderer refuses more as well)
    'maxTypedTextCharacters' => 200,
    // characters of a snapshot, a changed region or a design summary in one tool answer (a snapshot page is shortened to
    // the renderer's `snapshotMaxChars`: RENDER_SNAPSHOT_MAX_CHARS, 60,000; 20,000 for a renderer before 0.10.0)
    'maxAnswerCharacters' => 6000,
    // true: browserClick takes `upload` (files of the operator's drive by reference) and fills the file chooser the click
    // opens; the operator confirms each file and target first, and the form's submission asks again. Sent when a session
    // opens (a running session keeps its value). false: the click answers that uploads are switched off.
    'allowFileUploads' => false,
    // bytes one uploaded file may have (the renderer caps it at RENDER_UPLOAD_MAX_BYTES, 10 MiB, as well)
    'maxUploadBytes' => 10485760,
    // days a closed session and its event log are kept (app:agent-browser:purge-sessions); 0 = kept without a time limit
    'retentionDays' => 90,
];
