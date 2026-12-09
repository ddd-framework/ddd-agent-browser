<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Sessions\Answers;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * What became of a file chooser a click opened (`fileChoosers[]` of an `act` answer): filled with the click's uploads,
 * refused with the reason, or none opened.
 */
class BrowserFileChooserOutcome extends ValueObject
{
    public const string STATE_FILLED = 'filled';
    public const string STATE_REFUSED = 'refused';
    public const string STATE_NONE = 'none';

    /** @var string The refusal of a session opened without `allowFileUploads` */
    public const string REASON_UPLOADS_OFF = 'UPLOADS_OFF';

    /** @var string|null `filled`, `refused` or `none` */
    public ?string $state = null;

    /** @var string|null `UPLOADS_OFF`, `NO_FILES`, `CHOOSER_FAILED` */
    public ?string $reason = null;

    public ?string $message = null;

    /** @var string[] The names of the chosen files */
    public array $fileNames = [];

    public function isFilled(): bool
    {
        return $this->state === self::STATE_FILLED;
    }

    /** The outcome as one line of a tool answer */
    public function describe(): string
    {
        if ($this->isFilled()) {
            return 'File chooser filled: ' . implode(', ', $this->fileNames) . ($this->message !== null ? ' (' . $this->message . ')' : '')
                . '. The files leave the browser only when the page sends the form (a submission asks the operator).';
        }
        if ($this->state === self::STATE_NONE) {
            return 'The click opened no file chooser: nothing was chosen. Click the page\'s upload button or file field itself.';
        }
        return 'File chooser refused: ' . ($this->reason ?? 'FAILED') . ($this->message !== null ? ' (' . $this->message . ')' : '') . '.';
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
