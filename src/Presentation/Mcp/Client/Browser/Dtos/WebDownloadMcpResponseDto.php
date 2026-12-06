<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser\Dtos;

use DDD\Domain\AI\Entities\MCPPackages\MCPToolResponsePlatformNoteProvider;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/**
 * The answer of the download tools (saveWebPage, saveWebSite, saveWebFile, getWebDownload): the markdown answer and the
 * exact paths as facts (the job, its folder, the folder and manifest of the saved pages the answer lists — at most
 * {@see \DDD\Domain\AI\Services\Browser\Agents\BrowserDownloadAnswersService::LISTED_SAVED_PAGES}; a finished site
 * lists every page in site.json), so the model never builds a path from the address. The platform's guidance (where the paths are, use them as named, foreign content) goes beside
 * the result ({@see buildPlatformNoteForModel()}): inside it the injection screening reads it as an instruction.
 */
class WebDownloadMcpResponseDto extends BrowserMcpResponseDto implements MCPToolResponsePlatformNoteProvider
{
    /** @var string[] The platform's guidance for the model, beside the result */
    protected array $guidanceLines = [];

    /** @var string|null The download job (`dl-…`), for getWebDownload */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $download = null;

    /** @var string|null The job's state */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $state = null;

    /** @var string|null The job's folder in the own drive (`<web root>/<domain>`, or the folder the operator named) */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $folderPath = null;

    /** @var string[] The exact folder of each listed saved page (at most 10), as the drive holds it (`<web root>/<domain>/pages/<slug>`) */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public array $pageFolderPaths = [];

    /** @var string[] The manifest of each listed saved page as the drive holds it, in the order of `pageFolderPaths`; a page whose manifest the drive refused has none */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public array $manifestPaths = [];

    public function addGuidanceLine(?string $guidanceLine): static
    {
        if ($guidanceLine !== null && trim($guidanceLine) !== '') {
            $this->guidanceLines[] = $guidanceLine;
        }
        return $this;
    }

    public function buildPlatformNoteForModel(): ?string
    {
        return $this->guidanceLines !== [] ? implode("\n", $this->guidanceLines) : null;
    }
}
