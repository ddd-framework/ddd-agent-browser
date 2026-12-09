<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Sessions;

use DDD\Domain\AI\Entities\Conversations\Agent\Decisions\OwnerConsent\OwnerConsentReservation;
use DDD\Domain\Base\Entities\ValueObject;

/**
 * Files of the operator's drive handed to the session for the file chooser of the next click: the renderer's upload
 * ids, the names the page sees, and the operator's consent to mark used once the click ran.
 */
class BrowserSessionUploads extends ValueObject
{
    /** @var string[] The renderer's upload ids (`u1`) */
    public array $uploadIds = [];

    /** @var string[] The file names the page sees */
    public array $fileNames = [];

    public ?OwnerConsentReservation $ownerConsentReservation = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
