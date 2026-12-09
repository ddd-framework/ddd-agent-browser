<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Sessions\Answers;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The candidates of the renderer's logo ranking, best first
 *
 * @property BrowserLogoCandidate[] $elements
 * @method BrowserLogoCandidate[] getElements()
 * @method BrowserLogoCandidate|null first()
 * @method BrowserLogoCandidate|null getByUniqueKey(string $uniqueKey)
 */
class BrowserLogoCandidates extends ObjectSet
{
    /**
     * Reads the renderer's `candidates` list.
     * @param mixed $candidatesData
     * @return static
     */
    public static function fromRendererData(mixed $candidatesData): static
    {
        $browserLogoCandidates = new static();
        foreach (is_array($candidatesData) ? $candidatesData : [] as $candidateData) {
            if (is_object($candidateData)) {
                $browserLogoCandidate = BrowserLogoCandidate::fromRendererData($candidateData);
                $browserLogoCandidates->add($browserLogoCandidate);
            }
        }
        return $browserLogoCandidates;
    }

    /**
     * One line per candidate ({@see BrowserLogoCandidate::describe()})
     * @return string[]
     */
    public function describeLines(): array
    {
        $lines = [];
        foreach ($this->getElements() as $browserLogoCandidate) {
            $lines[] = $browserLogoCandidate->describe();
        }
        return $lines;
    }
}
