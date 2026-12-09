<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Sessions\Answers;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One candidate of the renderer's logo ranking (`logo`, and a logo skipped `UNSURE` by `analyse assets` or a capture):
 * its number (1–5), place, type, address, size and confidence. Every string comes from the page.
 */
class BrowserLogoCandidate extends ValueObject
{
    /** @var int|null The number of the list (1–5): `candidate` of `logo` saves it */
    public ?int $candidate = null;

    /** @var string|null The renderer's key of the element (compare it with the key shown before a save) */
    public ?string $key = null;

    /** @var string|null `homeLink`, `topLogo`, `declared`, `footer`, `appleTouchIcon`, `favicon` */
    public ?string $source = null;

    /** @var string|null `img`, `svg`, `background`, `declared`, `icon` */
    public ?string $type = null;

    public ?string $url = null;

    public ?int $width = null;

    public ?int $height = null;

    public ?string $alt = null;

    public ?int $score = null;

    /** @var float|null 0–1: its share of the top candidates, lowered for weak places */
    public ?float $confidence = null;

    /** @var string|null `schema.org` or `og:logo` when the site declares this picture as its logo */
    public ?string $declaredAs = null;

    /** @var string[] Why it ranks where it does */
    public array $reasons = [];

    public static function fromRendererData(object $candidateData): static
    {
        $browserLogoCandidate = new static();
        $browserLogoCandidate->candidate = is_numeric($candidateData->candidate ?? null) ? (int)$candidateData->candidate : null;
        $browserLogoCandidate->key = static::readText($candidateData->key ?? null);
        $browserLogoCandidate->source = static::readText($candidateData->source ?? null);
        $browserLogoCandidate->type = static::readText($candidateData->type ?? null);
        $browserLogoCandidate->url = static::readText($candidateData->url ?? null);
        $browserLogoCandidate->width = is_numeric($candidateData->width ?? null) ? (int)$candidateData->width : null;
        $browserLogoCandidate->height = is_numeric($candidateData->height ?? null) ? (int)$candidateData->height : null;
        $browserLogoCandidate->alt = is_string($candidateData->alt ?? null) ? $candidateData->alt : null;
        $browserLogoCandidate->score = is_numeric($candidateData->score ?? null) ? (int)$candidateData->score : null;
        $browserLogoCandidate->confidence = is_numeric($candidateData->confidence ?? null) ? (float)$candidateData->confidence : null;
        $browserLogoCandidate->declaredAs = static::readText($candidateData->declaredAs ?? null);
        foreach (is_array($candidateData->reasons ?? null) ? $candidateData->reasons : [] as $reason) {
            if (is_scalar($reason)) {
                $browserLogoCandidate->reasons[] = (string)$reason;
            }
        }
        return $browserLogoCandidate;
    }

    /** One line: `2. homeLink background 210×35 px · confidence 0.55 · https://…` (the address and alt text are page strings) */
    public function describe(): string
    {
        return ($this->candidate !== null ? $this->candidate . '. ' : '- ')
            . trim(($this->source ?? '?') . ' ' . ($this->type ?? ''))
            . ($this->width !== null && $this->height !== null ? ' ' . $this->width . '×' . $this->height . ' px' : '')
            . ($this->confidence !== null ? ' · confidence ' . number_format($this->confidence, 2) : '')
            . ($this->declaredAs !== null ? ' · declared as ' . $this->declaredAs : '')
            . ($this->url !== null ? ' · ' . $this->url : '');
    }

    protected static function readText(mixed $value): ?string
    {
        return is_scalar($value) && (string)$value !== '' ? (string)$value : null;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
