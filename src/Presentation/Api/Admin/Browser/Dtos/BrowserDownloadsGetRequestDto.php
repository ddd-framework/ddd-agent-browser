<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\Browser\Dtos;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;
use Symfony\Component\Validator\Constraints\Choice;

/** A page of the download jobs, newest first; a filter left out does not narrow */
class BrowserDownloadsGetRequestDto extends RequestDto
{
    /** @var string|null Only jobs in this state */
    #[Parameter(in: Parameter::QUERY, required: false)]
    #[Choice(choices: BrowserDownload::STATES)]
    public ?string $state = null;

    /** @var int|null Only the jobs of this conversation (the root of a delegation tree) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $conversationId = null;

    /** @var int|null Only the jobs run for this account */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $accountId = null;

    /** @var int|null Jobs of the page (default 50, at most 200) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $limit = null;

    /** @var int|null Jobs skipped before the page (default 0) */
    #[Parameter(in: Parameter::QUERY, required: false)]
    public ?int $offset = null;
}
