<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Input of `getWebDownload`: the state of a download job, or stop or resume it. */
class WebDownloadGetRequestDto extends RequestDto
{
    /** @var string|null The job id a save tool answered (`dl-42`); left out: the newest job of this conversation */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $download = null;

    /** @var string|null `stop` (keeps what is stored) or `resume` (continues where it stood) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $action = null;
}
