<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\Browser\Dtos;

use DDD\Domain\AI\Entities\MCPPackages\MCPToolResponsePlatformNoteProvider;

/**
 * The answer of a browser tool with the platform's guidance beside the result (what to do next: look at a picture
 * before calling it the logo, list the candidates instead of repeating a save): the result states facts only, the
 * injection screening would read guidance inside it as an instruction.
 */
class BrowserGuidedMcpResponseDto extends BrowserMcpResponseDto implements MCPToolResponsePlatformNoteProvider
{
    /** @var string[] The platform's guidance for the model, beside the result */
    protected array $guidanceLines = [];

    public function addGuidanceLine(?string $guidanceLine): static
    {
        if ($guidanceLine !== null && trim($guidanceLine) !== '' && !in_array($guidanceLine, $this->guidanceLines, true)) {
            $this->guidanceLines[] = $guidanceLine;
        }
        return $this;
    }

    public function buildPlatformNoteForModel(): ?string
    {
        return $this->guidanceLines !== [] ? implode("\n", $this->guidanceLines) : null;
    }
}
