<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser\Dtos;

use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Input of `browserListPictures`: the pictures of the session's page with their text, one page of the list. */
class PagePicturesListRequestDto extends PageAssetsFilterRequestDto
{
    /** @var string[] Kinds: image, background, svg; default image, background */
    #[Parameter(in: Parameter::BODY, required: false)]
    public array $kinds = [];

    /** @var string|null Case-insensitive regex (or plain text) over file path, alt, region and the picture's text (section, heading, caption, text, price, link) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $match = null;

    /** @var int|null Pictures per answer (default 30, at most 60) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $limit = null;

    /** @var string|null Only inside this element: a ref of the newest snapshot (`e12`) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $ref = null;

    /** @var int|null Shortest side in px (the larger of shown and natural size; default 48) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $minSize = null;

    /** @var bool|null Also mail and phone of a card */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?bool $details = null;

    /** @var string|null `none` (default), `sheet` (tiles of the files), `crop` (each card as painted) or `page` (the marked page area) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $picture = null;

    /** @var string[] With `picture`: the ids to show (e.g. the lines marked ?); default the shown lines */
    #[Parameter(in: Parameter::BODY, required: false)]
    public array $ids = [];
}
