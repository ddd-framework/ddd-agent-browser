<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Input of `browserSavePageSnapshot`: the session's page as it is now, as one folder of the own drive. */
class PageSnapshotSaveRequestDto extends RequestDto
{
    /** @var string|null A folder of the own drive for the snapshot folder (`research/competitors`); default `<web root>/<domain>/snapshots` */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $folder = null;

    /** @var int|null Megabytes the snapshot may store at most (default: what the renderer's store holds, about 96) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $maxMegabytes = null;
}
