<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\Browser\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** One download job (also stopping or resuming it) */
class BrowserDownloadGetRequestDto extends RequestDto
{
    /** @var int The job's id */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $browserDownloadId = 0;
}
