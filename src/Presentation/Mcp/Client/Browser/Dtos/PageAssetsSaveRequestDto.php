<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Input of `browserSaveAssets`: assets of the session's page by id or one element by ref, into the own drive. */
class PageAssetsSaveRequestDto extends RequestDto
{
    /** @var string[] Asset ids from browserListAssets, browserListPictures (`a3`, `a3#2`) or a text snapshot, at most 20 */
    #[Parameter(in: Parameter::BODY, required: false)]
    public array $ids = [];

    /** @var string[] File names parallel to `ids` (without extension; the record's name), e.g. ["jane-doe", "john-roe"] */
    #[Parameter(in: Parameter::BODY, required: false)]
    public array $names = [];

    /** @var string|null Instead of ids: an element's ref from the newest snapshot (`e14`); a link around a logo stands for its picture */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $ref = null;

    /** @var string|null `source` (the served file, largest srcset; default), `svg` (self-contained vector) or `png` (the element as painted) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $form = null;

    /** @var string|null A folder of the own drive (`research/brand`); default `<web root>/<domain>/assets` */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $folder = null;
}
