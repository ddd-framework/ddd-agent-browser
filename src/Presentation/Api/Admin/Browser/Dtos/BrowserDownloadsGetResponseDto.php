<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\Browser\Dtos;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloads;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** A page of the download jobs */
class BrowserDownloadsGetResponseDto extends RestResponseDto
{
    /** @var BrowserDownloads The jobs, newest first */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public BrowserDownloads $downloads;

    /** @var bool A further page exists */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $hasMore = false;
}
