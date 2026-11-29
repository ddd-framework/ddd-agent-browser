<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Input of `saveWebPage`: one or more pages (or the browser session's page as it is now) into the own drive. */
class WebPageSaveRequestDto extends RequestDto
{
    /** @var string|null One page address; without `url` and `urls`: the page open in the browser session, as it is now */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $url = null;

    /** @var string[] Several page addresses in one job (compare pages) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public array $urls = [];

    /** @var string[] What each page keeps: `text`, `html`, `images`, `screenshots` (default these four), `logo`, `stylesheets`, `fonts`, `media`, `all` (everything the page loaded, scripts too) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public array $parts = [];

    /** @var string|null `content` (default: pictures rendered at 64 px or more, plus social previews and icons) or `all` */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $images = null;

    /** @var string|null `desktop` (default) or `mobile` */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $device = null;
}
