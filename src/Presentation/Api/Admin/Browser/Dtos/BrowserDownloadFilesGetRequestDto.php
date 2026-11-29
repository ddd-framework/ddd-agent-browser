<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\Browser\Dtos;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;
use Symfony\Component\Validator\Constraints\Choice;

/** A page of the files of one download job, in order; a filter left out does not narrow */
class BrowserDownloadFilesGetRequestDto extends RequestDto
{
    /** @var int The job's id */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $browserDownloadId = 0;

    /** @var int|null Only the files of this page of the job */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $browserDownloadPageId = null;

    /** @var string|null Only files in this state */
    #[Parameter(in: Parameter::QUERY, required: false)]
    #[Choice(choices: BrowserDownloadFile::STATES)]
    public ?string $state = null;

    /** @var int|null Files of the page (default 50, at most 200) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $limit = null;

    /** @var int|null Files skipped before the page (default 0) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $offset = null;
}
