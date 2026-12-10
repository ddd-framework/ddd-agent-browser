<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser\Evals\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Input of `checkEvalPicturePageDrift`: the page of an evaluation case and what its gold was measured on */
class EvalPicturePageDriftRequestDto extends RequestDto
{
    /** @var string|null The page (a public http(s) address) */
    #[Parameter(in: Parameter::BODY, required: true)]
    public ?string $url = null;

    /** @var string[] Kinds read, as `browserListPictures` (default image, background) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public array $kinds = [];

    /** @var int|null Shortest side, as `browserListPictures` (default 48) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $minSize = null;

    /** @var int|null The number of listed pictures (places) the gold was measured with */
    #[Parameter(in: Parameter::BODY, required: true)]
    public ?int $pictureCount = null;

    /** @var string|null The content hash the gold was measured with ({@see \DDD\Presentation\Mcp\Client\Browser\Evals\BrowserEvalHarnessMCPPackage::buildContentHash()}) */
    #[Parameter(in: Parameter::BODY, required: true)]
    public ?string $contentHash = null;
}
