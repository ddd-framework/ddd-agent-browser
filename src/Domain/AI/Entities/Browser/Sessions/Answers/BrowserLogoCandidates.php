<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Sessions\Answers;

use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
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
    /** @var string[] The places of the site's own header logo (the home link, the top logo) */
    public const array HEADER_LOGO_SOURCES = ['homeLink', 'topLogo'];

    /** @var float The confidence the site's own header logo as SVG needs to be saved without a look at the sheet */
    public const float DIRECT_SAVE_HEADER_SVG_MINIMUM_CONFIDENCE = 0.5;

    /**
     * The candidate a bulk task saves at once, without a look at the contact sheet; null when the candidates are close
     * or uncertain (then the list and the sheet decide):
     * - the renderer's decision `clear`: the best scores at least 50 and leads the next one by at least 15 points, and
     *   it is no generic icon or GIF (renderer `decideLogo()`);
     * - or the best is the site's own header logo (home link or top logo) as SVG with a confidence of at least 0.5
     *   (its share of the top candidates: it outweighs all others together).
     */
    public function findDirectSaveCandidate(?string $logoDecision): ?BrowserLogoCandidate
    {
        $bestCandidate = $this->first();
        if ($bestCandidate === null || $bestCandidate->candidate === null) {
            return null;
        }
        if ($logoDecision === BrowserRendererContract::LOGO_DECISION_CLEAR) {
            return $bestCandidate;
        }
        $isHeaderSvg = in_array($bestCandidate->source, static::HEADER_LOGO_SOURCES, true) && $bestCandidate->type === 'svg';
        if ($isHeaderSvg && ($bestCandidate->confidence ?? 0.0) >= static::DIRECT_SAVE_HEADER_SVG_MINIMUM_CONFIDENCE) {
            return $bestCandidate;
        }
        return null;
    }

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
