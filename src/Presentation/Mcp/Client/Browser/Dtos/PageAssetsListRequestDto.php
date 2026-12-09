<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Input of `browserListAssets`: the assets of the session's page, one page of the list. */
class PageAssetsListRequestDto extends RequestDto
{
    /** @var string[] Kinds to list: image, background, svg, icon, stylesheet, font, media, document, data; empty = all */
    #[Parameter(in: Parameter::BODY, required: false)]
    public array $kinds = [];

    /** @var int|null The `nextCursor` of the previous answer */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $cursor = null;

    /** @var int|null Assets per answer (default 50, at most 200) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $limit = null;
}
