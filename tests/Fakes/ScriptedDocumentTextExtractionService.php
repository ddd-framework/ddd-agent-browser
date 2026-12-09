<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes;

use DDD\Domain\AI\Entities\Documents\AgentDocumentSettings;
use DDD\Domain\AI\Entities\Documents\AgentDocumentText;
use DDD\Domain\AI\Entities\Drives\AgentDriveFileContent;
use DDD\Domain\AI\Services\Documents\AgentDocumentTextExtractionService;

/** ddd-agents' document text extraction without poppler: answers the scripted pages and records the files handed */
class ScriptedDocumentTextExtractionService extends AgentDocumentTextExtractionService
{
    /** @var string[] The page texts every extraction answers */
    public array $pageTexts = ['Price list', 'Opening hours'];

    /** @var AgentDriveFileContent[] The files handed */
    public array $extractedFiles = [];

    public function extractDocumentText(AgentDriveFileContent $agentDriveFileContent, ?AgentDocumentSettings $settings = null): AgentDocumentText
    {
        $this->extractedFiles[] = $agentDriveFileContent;
        $agentDocumentText = new AgentDocumentText();
        $agentDocumentText->sha256 = $agentDriveFileContent->sha256;
        $agentDocumentText->documentKind = AgentDocumentText::KIND_PDF;
        $agentDocumentText->pageTexts = $this->pageTexts;
        $agentDocumentText->totalPageCount = count($this->pageTexts);
        return $agentDocumentText;
    }
}
