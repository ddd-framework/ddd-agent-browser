<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Origins;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The texts a model-written URL or typed text may come from without asking the operator: what the operator wrote, what
 * tool results showed in this conversation and its delegation children, and the hosts the application names as known
 * for the conversation's agent space ({@see \DDD\Domain\AI\Services\Browser\BrowserOriginRulesService}).
 */
class BrowserOriginTexts extends ValueObject
{
    /** @var string[] The operator's messages */
    public array $operatorTexts = [];

    /** @var string[] The results of the tool calls of the conversation and of its delegation children (sub-agents) */
    public array $resultTexts = [];

    /**
     * @var string[] The results of the tools that answer with a sub-agent's own words (`delegate`,
     *      `check_delegations`, `message_sub_agent`): a full address in them counts as before, a host they merely name
     *      does not (that text is written by a model; the sub-agent's own tool results are in {@see $resultTexts})
     */
    public array $subAgentAnswerTexts = [];

    /**
     * @var string[] Hosts the application names as known for the conversation's agent space (its own website, listing
     *      pages), lower case without `www.` ({@see \DDD\Domain\AI\Services\Browser\BrowserOriginRulesService::findKnownHostsOfAgentSpace()})
     */
    public array $knownHosts = [];

    /** @var string|null The page the conversation's browser session shows now; null without an open session */
    public ?string $sessionPageUrl = null;

    /**
     * @param string[] $operatorTexts
     * @param string[] $resultTexts
     * @return static
     */
    public static function fromTexts(array $operatorTexts, array $resultTexts): static
    {
        $browserOriginTexts = new static();
        $browserOriginTexts->operatorTexts = array_values($operatorTexts);
        $browserOriginTexts->resultTexts = array_values($resultTexts);
        return $browserOriginTexts;
    }

    /**
     * The results a full address may come from: the tool results and the sub-agents' answers.
     * @return string[]
     */
    public function getResultTextsWithSubAgentAnswers(): array
    {
        return array_merge($this->resultTexts, $this->subAgentAnswerTexts);
    }
}
