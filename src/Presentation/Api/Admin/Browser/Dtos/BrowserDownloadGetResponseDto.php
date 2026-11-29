<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\Browser\Dtos;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPages;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** One download job with its pages (at most 500; a site's site.json lists all) */
class BrowserDownloadGetResponseDto extends RestResponseDto
{
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public BrowserDownload $download;

    /** @var BrowserDownloadPages The job's pages in order (empty for a file job) */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public BrowserDownloadPages $pages;
}
