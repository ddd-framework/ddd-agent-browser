<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser\Evals\Dtos;

use DDD\Domain\Base\Entities\LlmMarkdownRenderable;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/**
 * The verdict of `checkEvalPicturePageDrift` in the shape of the drift check of ddd-agents' evaluation cases
 * (`drift`: `{drifted, detail}`), with what was measured.
 */
class EvalPicturePageDriftResponseDto extends RestResponseDto implements LlmMarkdownRenderable
{
    /** @var bool Whether the page no longer is what the gold describes */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $drifted = false;

    /** @var string What was compared, as the operator reads it */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public string $detail = '';

    /** @var int The places the page lists now */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $pictureCount = 0;

    /** @var string The content hash of the page now */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public string $contentHash = '';

    public function toLlmMarkdown(): string
    {
        return ($this->drifted ? 'DRIFTED: ' : 'no drift: ') . $this->detail;
    }
}
