<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\Browser\Dtos;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFiles;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** A page of the files of one download job */
class BrowserDownloadFilesGetResponseDto extends RestResponseDto
{
    /** @var BrowserDownloadFiles The files in order */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public BrowserDownloadFiles $files;

    /** @var bool A further page exists */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $hasMore = false;
}
