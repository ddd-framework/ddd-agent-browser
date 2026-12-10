<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/**
 * The filter and paging fields `browserListAssets` and `browserListPictures` share: kinds, `match` (PCRE in PHP, plain
 * text when it is no regex), regions, the form of addresses, cursor and limit.
 */
class PageAssetsFilterRequestDto extends RequestDto
{
    /** @var string[] Kinds to list: image, background, svg, icon, stylesheet, font, media, document, data; empty = all */
    #[Parameter(in: Parameter::BODY, required: false)]
    public array $kinds = [];

    /** @var string|null Case-insensitive regex (or plain text) over address path, file name, alt text, region */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $match = null;

    /** @var string[] Regions to keep: header, nav, footer, aside, main, top, page */
    #[Parameter(in: Parameter::BODY, required: false)]
    public array $regions = [];

    /** @var string|null Addresses: relative (default: own host as path, long queries cut), full, none */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $urls = null;

    /** @var int|null The `nextCursor` of the previous answer */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $cursor = null;

    /** @var int|null Per answer (default 50, filtered 20; at most 200) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $limit = null;
}
