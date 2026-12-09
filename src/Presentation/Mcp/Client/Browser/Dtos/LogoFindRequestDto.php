<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Input of `browserFindLogo`: the logo candidates of the session's page, or the files of one chosen candidate. */
class LogoFindRequestDto extends RequestDto
{
    /** @var int|null The number of a candidate of the list this tool answered (1–5): saves that candidate's logo files */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $candidate = null;

    /**
     * @var bool|null A bulk task: saves the best candidate at once when it is clear (the renderer's `clear`, or the
     *     site's header logo as SVG with confidence ≥ 0.5); otherwise answers the list with the contact sheet
     */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?bool $saveIfClear = null;

    /** @var string|null An element's ref from the newest snapshot (`e3`): searches only inside it */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $ref = null;
}
