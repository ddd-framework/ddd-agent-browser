<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Sessions\Answers;

use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Exceptions\BadRequestException;

/**
 * The filter of `browserListAssets` and `browserListPictures` that PHP applies to the renderer's list: `match` (a
 * case-insensitive regex, or plain text when it is no regex) over the address path with its file name, the alt text,
 * the region and, for a picture of `browserListPictures`, its text (section, heading, caption, text, price, legend,
 * before, after, hidden text, link) and the id, class and title words of picture and card; and `regions`. The renderer
 * never runs a pattern of the model: it filters only by kind, PHP pages over the matches.
 */
class BrowserPageAssetsFilter extends ValueObject
{
    /** @var int Characters a `match` pattern may have */
    public const int MAX_PATTERN_LENGTH = 200;

    /** @var string The delimiter the pattern is compiled with */
    protected const string DELIMITER = '~';

    /** @var string|null The compiled pattern (`~logo|brand~iu`); null = no text filter */
    public ?string $compiledPattern = null;

    /** @var string|null The pattern as the caller wrote it */
    public ?string $pattern = null;

    /** @var bool Whether the pattern was no valid regex and is matched as plain text */
    public bool $isPlainText = false;

    /** @var string[] Regions to keep; empty = all */
    public array $regions = [];

    /**
     * The filter of a call. A pattern that does not compile is matched as plain text, unless it holds `|` or `\`
     * (written as a regex): that one is refused with the compiler's message.
     *
     * @param string[] $regions
     * @throws BadRequestException
     */
    public static function fromArguments(?string $match, array $regions): static
    {
        $browserPageAssetsFilter = new static();
        foreach ($regions as $region) {
            $region = strtolower(trim((string)$region));
            if ($region === '') {
                continue;
            }
            if (!in_array($region, BrowserRendererContract::ASSET_REGIONS, true)) {
                throw new BadRequestException('`regions` takes ' . implode(', ', BrowserRendererContract::ASSET_REGIONS) . '; "' . mb_substr($region, 0, 40) . '" is none.');
            }
            $browserPageAssetsFilter->regions[$region] = $region;
        }
        $browserPageAssetsFilter->regions = array_values($browserPageAssetsFilter->regions);
        $pattern = $match !== null ? trim($match) : '';
        if ($pattern === '') {
            return $browserPageAssetsFilter;
        }
        if (mb_strlen($pattern) > static::MAX_PATTERN_LENGTH || !mb_check_encoding($pattern, 'UTF-8')) {
            throw new BadRequestException('`match` is at most ' . static::MAX_PATTERN_LENGTH . ' characters of text, e.g. "logo|brand".');
        }
        $browserPageAssetsFilter->pattern = $pattern;
        $compiledPattern = static::DELIMITER . static::escapeDelimiter($pattern) . static::DELIMITER . 'imu';
        $compileError = static::findCompileError($compiledPattern);
        if ($compileError === null) {
            $browserPageAssetsFilter->compiledPattern = $compiledPattern;
            return $browserPageAssetsFilter;
        }
        if (str_contains($pattern, '|') || str_contains($pattern, '\\')) {
            throw new BadRequestException('`match` "' . mb_substr($pattern, 0, 60) . '" is no valid regex (' . $compileError . '): fix it, e.g. "logo|brand", or pass plain text.');
        }
        $plainText = trim($pattern, '*');
        if ($plainText === '') {
            throw new BadRequestException('`match` needs text to look for, e.g. "logo".');
        }
        $browserPageAssetsFilter->isPlainText = true;
        $browserPageAssetsFilter->compiledPattern = static::DELIMITER . preg_quote($plainText, static::DELIMITER) . static::DELIMITER . 'imu';
        return $browserPageAssetsFilter;
    }

    public function isEmpty(): bool
    {
        return $this->compiledPattern === null && $this->regions === [];
    }

    /**
     * @throws BadRequestException when the pattern fails on this page (backtracking limit)
     */
    public function matches(BrowserPageAsset $browserPageAsset): bool
    {
        if ($this->regions !== [] && !in_array((string)$browserPageAsset->region, $this->regions, true)) {
            return false;
        }
        if ($this->compiledPattern === null) {
            return true;
        }
        $matchResult = preg_match($this->compiledPattern, static::buildMatchText($browserPageAsset));
        if ($matchResult === false) {
            throw new BadRequestException('`match` "' . mb_substr((string)$this->pattern, 0, 60) . '" failed on this page (' . preg_last_error_msg() . '): use a simpler pattern, e.g. "logo|brand".');
        }
        return $matchResult === 1;
    }

    /** `match "logo|brand" in header, footer` */
    public function describe(): string
    {
        $parts = [];
        if ($this->pattern !== null) {
            $parts[] = 'match "' . $this->pattern . '"' . ($this->isPlainText ? ' (as text)' : '');
        }
        if ($this->regions !== []) {
            $parts[] = 'in ' . implode(', ', $this->regions);
        }
        return implode(' ', $parts);
    }

    /** What `match` reads of an asset: the address paths (decoded) with file names, the alt text, the region and a picture's text */
    public static function buildMatchText(BrowserPageAsset $browserPageAsset): string
    {
        $texts = [];
        foreach ([$browserPageAsset->url, $browserPageAsset->largestUrl] as $url) {
            $path = static::findPathOfUrl($url);
            if ($path !== null) {
                $texts[] = $path;
            }
        }
        if ($browserPageAsset->alt !== null && $browserPageAsset->alt !== '') {
            $texts[] = $browserPageAsset->alt;
        }
        if ($browserPageAsset->region !== null) {
            $texts[] = $browserPageAsset->region;
        }
        $browserPageAssetContext = $browserPageAsset->context;
        if ($browserPageAssetContext !== null) {
            foreach (['section', 'heading', 'caption', 'text', 'price', 'was', 'legend', 'before', 'after', 'hidden', 'link', 'linkLabel'] as $fieldName) {
                if ($browserPageAssetContext->{$fieldName} !== null) {
                    $texts[] = $browserPageAssetContext->{$fieldName};
                }
            }
        }
        if ($browserPageAsset->attributeWords !== null) {
            $texts[] = $browserPageAsset->attributeWords;
        }
        $matchText = implode("\n", $texts);
        return mb_check_encoding($matchText, 'UTF-8') ? $matchText : mb_convert_encoding($matchText, 'UTF-8', 'UTF-8');
    }

    /** The decoded path of an http(s) address (`/wp-content/uploads/logo.svg`); the MIME type of a data URI; else null */
    public static function findPathOfUrl(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }
        if (str_starts_with(strtolower($url), 'data:')) {
            return strtolower(strtok(substr($url, 5), ';,') ?: '');
        }
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return null;
        }
        $decodedPath = rawurldecode($path);
        return mb_check_encoding($decodedPath, 'UTF-8') ? $decodedPath : $path;
    }

    /** The pattern with every unescaped delimiter escaped */
    protected static function escapeDelimiter(string $pattern): string
    {
        $escapedPattern = '';
        $length = strlen($pattern);
        for ($position = 0; $position < $length; $position++) {
            $character = $pattern[$position];
            if ($character === '\\' && $position + 1 < $length) {
                $escapedPattern .= $character . $pattern[++$position];
                continue;
            }
            $escapedPattern .= $character === static::DELIMITER ? '\\' . static::DELIMITER : $character;
        }
        return $escapedPattern;
    }

    /** The compiler's message for a pattern that does not compile; null when it compiles */
    protected static function findCompileError(string $compiledPattern): ?string
    {
        error_clear_last();
        if (@preg_match($compiledPattern, '') !== false) {
            return null;
        }
        $lastError = error_get_last();
        $message = is_array($lastError) ? (string)$lastError['message'] : preg_last_error_msg();
        return trim((string)preg_replace('/^preg_match\(\):\s*(Compilation failed:\s*)?/i', '', $message));
    }
}
