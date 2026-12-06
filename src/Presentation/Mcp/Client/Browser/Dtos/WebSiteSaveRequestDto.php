<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Input of `saveWebSite`: a whole site from its start page into the own drive, as a job. */
class WebSiteSaveRequestDto extends RequestDto
{
    /** @var string The start page; only pages of its host are followed */
    #[Parameter(in: Parameter::BODY, required: true)]
    public string $url = '';

    /** @var string|null Only pages whose path starts with this (`/blog/`) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $pathPrefix = null;

    /** @var int|null Pages at most, only when the operator named a number; default the whole site */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $maxPages = null;

    /** @var int|null Link depth from the start page, only when the operator named one */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $maxDepth = null;

    /** @var string[] What each page keeps (default `text`, `html`, `images`); see saveWebPage */
    #[Parameter(in: Parameter::BODY, required: false)]
    public array $parts = [];

    /** @var string|null A folder of the own drive (`research/sponsors`) instead of `<web root>/<domain>`; pages, assets and site.json go in there */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $folder = null;
}
