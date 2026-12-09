<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Input of `saveWebFile`: files by address (a PDF, a video, an archive) into the own drive. */
class WebFileSaveRequestDto extends RequestDto
{
    /** @var string|null One file address */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $url = null;

    /** @var string[] Several file addresses */
    #[Parameter(in: Parameter::BODY, required: false)]
    public array $urls = [];

    /** @var string|null A link's ref in the browser session's newest snapshot (`e12`): the file it points to */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $ref = null;

    /** @var string|null A folder of the own drive (`research/funding`); default `<web root>/<domain>/files` */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $folder = null;
}
