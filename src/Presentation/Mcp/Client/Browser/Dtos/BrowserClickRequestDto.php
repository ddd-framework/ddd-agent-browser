<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Input of `browserClick`. */
class BrowserClickRequestDto extends RequestDto
{
    /** @var string The ref of the link or button (from the newest snapshot) */
    #[Parameter(in: Parameter::BODY, required: true)]
    public string $ref = '';

    /**
     * @var bool|null true: the click starts a file download (a PDF behind a button); the file is saved into the own drive
     *      (`<web root>/<domain>/files`, or `folder`) and the answer names it, or why it was refused
     */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?bool $download = null;

    /** @var string|null With `download`: a folder of the own drive (`research/prices`) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $folder = null;

    /**
     * @var string[]|null Files of the own drive (`drive/812` or a path) for the file chooser this click opens (an upload
     *      button or file field); only where the platform allows uploads, after the operator's yes
     */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?array $upload = null;
}
