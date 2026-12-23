<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser\Agents;

use DDD\Domain\AI\Entities\MCPPackages\ToolResultUntrustedSegments;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Sessions\Answers\BrowserFileChooserOutcome;
use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionAnswer;
use DDD\Domain\AI\Services\Browser\BrowserAccessService;
use DDD\Infrastructure\Libs\PhotoUtils\PhotoUtils;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Infrastructure\Untrusted\RasterImageDecoder;

/**
 * The texts the session tools answer with: compact markdown, page strings inside untrusted marks, and the refusal
 * sentences that name the next move. A screenshot is cut into parts of 4,000 px shown as two pictures each.
 */
class BrowserAgentAnswersService extends Service
{
    /** @var string The source name of every marked passage */
    public const string UNTRUSTED_SOURCE = 'web page';

    /** @var int Pixels of one screenshot part (two pictures) */
    public const int SCREENSHOT_PART_HEIGHT = 4000;

    /** @var int Pixels of one picture of a part */
    public const int SCREENSHOT_SEGMENT_HEIGHT = 2000;

    /**
     * The sentence for an answer the tool cannot use, with the next move; null for an answer that can be shown.
     * @param BrowserSessionAnswer $browserSessionAnswer
     * @return string|null
     */
    public function buildRefusalText(BrowserSessionAnswer $browserSessionAnswer): ?string
    {
        if ($browserSessionAnswer->isRendererFault()) {
            return match ($browserSessionAnswer->httpStatusCode) {
                429 => 'The browser is busy (BUSY): retry in ' . ($browserSessionAnswer->retryAfterSeconds ?? 30) . ' s, not at once.',
                404 => 'The browser renderer offers no sessions here (its role is not `session`, or the image is older than the contract): tell the operator; the session tools cannot run.',
                401 => 'The browser renderer refused this platform\'s token: tell the operator.',
                null => 'The browser renderer did not answer (' . ($browserSessionAnswer->error ?? 'no answer') . '): try once more later.',
                default => 'The browser renderer failed (HTTP ' . $browserSessionAnswer->httpStatusCode . ': ' . ($browserSessionAnswer->error ?? 'no detail') . ').',
            };
        }
        return match ($browserSessionAnswer->reason) {
            BrowserRendererContract::REASON_OK, BrowserRendererContract::REASON_CLOSED => null,
            BrowserRendererContract::REASON_SESSION_GONE => 'SESSION_GONE' . ($browserSessionAnswer->sessionGoneCause !== null ? ' (' . $browserSessionAnswer->sessionGoneCause . ')' : '') . ': the browser session ended. Open the page again with browserNavigate.',
            BrowserRendererContract::REASON_STALE_REF => 'STALE_REF: that ref is not in the tab\'s newest snapshot, or the page changed. Take browserSnapshot (mode interactive) and use a ref from it.',
            BrowserRendererContract::REASON_FIELD_REFUSED => 'FIELD_REFUSED: that field takes a password, PIN, TAN, card or bank data; typing into it is refused. A login or payment wall ends the path: say so.',
            BrowserRendererContract::REASON_NOT_A_FIELD => 'NOT_A_FIELD: that ref is no text field. Take browserSnapshot (mode interactive) and pick a field\'s ref.',
            BrowserRendererContract::REASON_INVALID_OPTION => 'INVALID_OPTION: the field offers none of these values. Read its options in browserSnapshot (mode interactive) and pick one of them.',
            BrowserRendererContract::REASON_RELEASE_INVALID => 'RELEASE_INVALID: the operator\'s release no longer fits (expired after 15 minutes, other values, or another session). Nothing was sent. Repeat the action to ask the operator again.',
            BrowserRendererContract::REASON_ACTION_FAILED => 'ACTION_FAILED: the page did not take the action (element hidden, covered or disabled). Take a snapshot, scroll it into view or pick another ref; do not repeat it unchanged.',
            BrowserRendererContract::REASON_ACTION_TIMEOUT => 'ACTION_TIMEOUT: the page did not react in time. Take a snapshot to see its state before you try again.',
            BrowserRendererContract::REASON_TAB_LIMIT => 'TAB_LIMIT: the session has as many tabs as it may (' . ($browserSessionAnswer->reasonMessage ?? 'the renderer\'s limit') . '). Close one with browserTabs (action close) first.',
            BrowserFileChooserOutcome::REASON_UPLOADS_OFF => 'UPLOADS_OFF: this browser session takes no files (opened before uploads were switched on, or the platform has them off). Nothing was chosen or clicked.',
            BrowserRendererContract::REASON_NO_SUCH_TAB => 'NO_SUCH_TAB: that tab does not exist. List the tabs with browserTabs.',
            BrowserRendererContract::REASON_LIMIT_REACHED => 'LIMIT_REACHED: the session used up its navigations, time or transfer. Close it with browserClose and say what you found so far; open a new session only if the task needs it.',
            BrowserRendererContract::REASON_OUT_OF_RANGE => 'OUT_OF_RANGE: that part or position is beyond the page. Use a smaller part number (part 1 is the top).',
            BrowserRendererContract::REASON_NO_PAGE => 'NO_PAGE: the tab shows no page yet. Open one with browserNavigate.',
            BrowserRendererContract::REASON_UNSUPPORTED_FRAME => 'UNSUPPORTED_FRAME: this analysis works only on the main page, not inside an embedded frame. Pick a ref without the frame prefix.',
            BrowserRendererContract::REASON_CAPTURE_GONE => 'CAPTURE_GONE: the renderer no longer holds that capture (a newer one replaced it, or the session closed). Download the page again.',
            BrowserRendererContract::REASON_HTTP_ERROR => 'HTTP_ERROR: the server answered with an error status. Say so; try the address once more only if the status was temporary.',
            BrowserRendererContract::REASON_BUSY => 'BUSY: the session is still working on earlier actions. Wait a few seconds, then try once more.',
            BrowserRendererContract::REASON_BLOCKED => 'BLOCKED: the address is not public (or a redirect led to one). Nothing was loaded; do not retry it.',
            BrowserRendererContract::REASON_UNRESOLVABLE => 'UNRESOLVABLE: the host name does not exist. Check the address for a typo; do not guess others.',
            BrowserRendererContract::REASON_TOO_MANY_REDIRECTS => 'TOO_MANY_REDIRECTS: the site redirects in a loop. Do not retry it.',
            BrowserRendererContract::REASON_FETCH_FAILED => 'FETCH_FAILED: the site did not deliver the page. Try once more later or say it is unreachable.',
            BrowserRendererContract::REASON_TLS_INVALID => 'TLS_INVALID: the server\'s TLS certificate is not valid (expired, self-signed, an incomplete chain or another host\'s name), so nothing was fetched. Do not retry it; say the site\'s certificate is broken.',
            BrowserRendererContract::REASON_BOT_CHALLENGE => 'BOT_CHALLENGE' . ($browserSessionAnswer->challengeVendor !== null ? ' (' . $browserSessionAnswer->challengeVendor . ')' : '') . ': the site shows a bot challenge. It is never solved; one attempt per site. Read the text with getWebPageAsMarkdown if it is offered.',
            BrowserRendererContract::REASON_TIMEOUT => 'TIMEOUT: the page did not answer in time. Try once more or say it is too slow.',
            BrowserRendererContract::REASON_NOT_LISTED => 'NOT_LISTED: the tab\'s page has no picture list (it navigated since, or none was made). Call browserListPictures without `picture` first, then ask for the picture.',
            BrowserRendererContract::REASON_CONSENT_REQUIRED => $this->buildDroppedSubmissionsText($browserSessionAnswer),
            // reasons of the stateless route's own-page renders (host code, never a session): named should one reach a session
            BrowserRendererContract::REASON_WINDOW_VALUE_NOT_SET, BrowserRendererContract::REASON_WINDOW_VALUE_TOO_LARGE,
            BrowserRendererContract::REASON_WINDOW_VALUE_NOT_SERIALIZABLE, BrowserRendererContract::REASON_WINDOW_VALUE_TIMEOUT
                => $browserSessionAnswer->reason . ': the page\'s value could not be read. Browser sessions read no page values; describe what the page shows instead.',
            BrowserRendererContract::REASON_OWN_PAGE_REFUSED => 'OWN_PAGE_REFUSED: the renderer opens this host only for the platform\'s own pages. Nothing was loaded; do not retry it.',
            null => 'The browser renderer answered without an outcome.',
            default => $browserSessionAnswer->reason . ': the action did not complete.',
        };
    }

    /**
     * The sentence for requests the renderer dropped for good (script requests that carried typed text to another
     * site): there is no release and nothing to ask the operator.
     * @param BrowserSessionAnswer $browserSessionAnswer
     * @return string
     */
    public function buildDroppedSubmissionsText(BrowserSessionAnswer $browserSessionAnswer): string
    {
        $targets = [];
        foreach ($browserSessionAnswer->submissions?->getElements() ?? [] as $browserSubmission) {
            if (!$browserSubmission->isReleasable()) {
                $targets[] = strtoupper((string)$browserSubmission->method) . ' ' . $browserSubmission->target;
            }
        }
        return 'DROPPED: the page tried to send your typed text to another site by script (' . implode(', ', array_unique($targets))
            . '). That request was dropped for good; there is no release, so do not ask the operator for it. Continue without it or say the page needs it.';
    }

    /**
     * The answer of a navigation: status line and the outline snapshot.
     * @param BrowserSessionAnswer $browserSessionAnswer
     * @return string
     */
    public function buildNavigationText(BrowserSessionAnswer $browserSessionAnswer): string
    {
        $statusParts = ['Opened ' . ($browserSessionAnswer->finalUrl ?? '?')];
        if ($browserSessionAnswer->statusCode !== null) {
            $statusParts[] = 'HTTP ' . $browserSessionAnswer->statusCode;
        }
        if ($browserSessionAnswer->tab !== null) {
            $statusParts[] = 'tab ' . $browserSessionAnswer->tab;
        }
        if ($browserSessionAnswer->redirects !== []) {
            $statusParts[] = 'redirects: ' . implode(' → ', $browserSessionAnswer->redirects);
        }
        if ($browserSessionAnswer->consentCmp !== null || $browserSessionAnswer->consentAction !== null) {
            $statusParts[] = 'cookie banner: ' . strtolower((string)($browserSessionAnswer->consentAction ?? 'none')) . ($browserSessionAnswer->consentCmp !== null ? ' (' . $browserSessionAnswer->consentCmp . ')' : '');
        }
        $lines = [implode(' · ', $statusParts)];
        if ($browserSessionAnswer->title !== null) {
            $lines[] = 'Title: ' . ToolResultUntrustedSegments::wrapSingleLine(static::UNTRUSTED_SOURCE, $browserSessionAnswer->title);
        }
        if ($browserSessionAnswer->snapshotText !== null) {
            $lines[] = $this->wrapPageText($this->expandFileLinks($browserSessionAnswer->snapshotText, $browserSessionAnswer->finalUrl));
        }
        $lines[] = 'Next: browserSnapshot (interactive) for links and fields with refs, (text) to read a region.';
        return implode("\n", $lines);
    }

    /**
     * The answer of a snapshot: the asked view and the cursor of the next page.
     * @param BrowserSessionAnswer $browserSessionAnswer
     * @return string
     */
    public function buildSnapshotText(BrowserSessionAnswer $browserSessionAnswer): string
    {
        $lines = [($browserSessionAnswer->finalUrl !== null ? $browserSessionAnswer->finalUrl . "\n" : '') . $this->wrapPageText($this->expandFileLinks((string)$browserSessionAnswer->snapshotText, $browserSessionAnswer->finalUrl))];
        if ($browserSessionAnswer->nextCursor !== null) {
            $lines[] = 'More: browserSnapshot with cursor "' . $browserSessionAnswer->nextCursor . '".';
        }
        return implode("\n", $lines);
    }

    /**
     * The answer of an act: what changed.
     * @param BrowserSessionAnswer $browserSessionAnswer
     * @param string $actDescription what was done (`Clicked e12`)
     * @return string
     */
    public function buildActText(BrowserSessionAnswer $browserSessionAnswer, string $actDescription): string
    {
        $statusParts = [$actDescription];
        if ($browserSessionAnswer->navigated === true) {
            $statusParts[] = 'navigated to ' . ($browserSessionAnswer->finalUrl ?? '?');
        } elseif ($browserSessionAnswer->finalUrl !== null) {
            $statusParts[] = 'still on ' . $browserSessionAnswer->finalUrl;
        }
        if ($browserSessionAnswer->newTabs !== []) {
            $statusParts[] = 'opened tab ' . implode(', ', $browserSessionAnswer->newTabs);
        } elseif ($browserSessionAnswer->newTab !== null) {
            $statusParts[] = 'opened tab ' . $browserSessionAnswer->newTab;
        }
        if ($browserSessionAnswer->dialogs !== []) {
            $statusParts[] = count($browserSessionAnswer->dialogs) . ' dialog(s) dismissed';
        }
        if ($browserSessionAnswer->releaseUsed === true) {
            $statusParts[] = 'the released request was sent';
        } elseif ($browserSessionAnswer->releaseUsed === false) {
            $statusParts[] = 'the release was not used (no matching request)';
        }
        $lines = [implode(' · ', $statusParts)];
        if ($browserSessionAnswer->title !== null && $browserSessionAnswer->navigated === true) {
            $lines[] = 'Title: ' . ToolResultUntrustedSegments::wrapSingleLine(static::UNTRUSTED_SOURCE, $browserSessionAnswer->title);
        }
        if ($browserSessionAnswer->frameUrls !== []) {
            $lines[] = 'Frames loaded: ' . implode(', ', array_map(
                static fn (string $frameUrl): string => ToolResultUntrustedSegments::wrapSingleLine(static::UNTRUSTED_SOURCE, $frameUrl),
                $browserSessionAnswer->frameUrls
            ));
        }
        $lines[] = $browserSessionAnswer->changed !== null
            ? 'Changed:' . "\n" . $this->wrapPageText($this->expandFileLinks($browserSessionAnswer->changed, $browserSessionAnswer->finalUrl))
            : 'Nothing visible changed.';
        return implode("\n", $lines);
    }

    /**
     * The tabs of a session, one line each.
     * @param BrowserSessionAnswer $browserSessionAnswer
     * @return string
     */
    public function buildTabsText(BrowserSessionAnswer $browserSessionAnswer): string
    {
        $lines = [];
        foreach ($browserSessionAnswer->tabs?->getElements() ?? [] as $browserTab) {
            $lines[] = '- ' . $browserTab->tab . ($browserTab->active ? ' (active)' : '') . ' · ' . $browserTab->url . ' · '
                . ToolResultUntrustedSegments::wrapSingleLine(static::UNTRUSTED_SOURCE, (string)($browserTab->title ?? ''));
        }
        return $lines === [] ? 'No tab is open.' : implode("\n", $lines);
    }

    /**
     * Cuts a screenshot into pictures of SCREENSHOT_SEGMENT_HEIGHT px; only PNG and JPEG are taken.
     * @param BrowserSessionAnswer $browserSessionAnswer
     * @return string[] the pictures, base64; empty when the image is no PNG or JPEG
     */
    public function buildScreenshotPictures(BrowserSessionAnswer $browserSessionAnswer): array
    {
        $imageBytes = base64_decode((string)$browserSessionAnswer->imageContent, true);
        if ($imageBytes === false || $imageBytes === '') {
            return [];
        }
        $imageFormat = RasterImageDecoder::detectFormat($imageBytes);
        if (!in_array($imageFormat, [RasterImageDecoder::FORMAT_PNG, RasterImageDecoder::FORMAT_JPEG], true)) {
            return [];
        }
        $imageSlices = PhotoUtils::sliceImageVertically($imageBytes, static::SCREENSHOT_SEGMENT_HEIGHT, 2);
        if ($imageSlices === null) {
            return [];
        }
        $pictures = [];
        foreach ($imageSlices as $imageSlice) {
            $pictures[] = base64_encode($imageSlice);
        }
        return $pictures;
    }

    /** @var string A click with `download: true` that started no download, and the page shows nothing that explains it */
    public const string NO_CLICK_DOWNLOAD_TEXT = 'No download started with this click (the link opened a page, or the browser renderer is older than click downloads).';

    /**
     * @var string A click with `download: true` that started no download but opened an overlay (`%s` = what: the new
     *      fragment of the address and/or the covering layer, as page text)
     */
    public const string CLICK_OPENED_OVERLAY_TEXT = 'No download started: the page opened an overlay (%s), likely an ad interstitial. Close it (e.g. browserPressKey Escape, or click its close button) and click again, or save the file with saveWebFile and the link\'s ref.';

    /** @var string A click with `download: true` after which the renderer waited and the page shows a waiting page */
    public const string NO_DOWNLOAD_YET_WAITING_PAGE_TEXT = 'No download started yet: the page shows a waiting page; the download may start later.';

    /** @var string A click with `download: true` after which the renderer waited and nothing changed (`%d` = seconds) */
    public const string NO_DOWNLOAD_WITHIN_WAIT_TEXT = 'No download started within %d s of the click.';

    /**
     * @var string Added to {@see CLICK_OPENED_OVERLAY_TEXT} when the fragment is Google's ad interstitial
     *      (`#google_vignette`): the page without the fragment shows no interstitial (`%s` = that address, as page text)
     */
    public const string GOOGLE_VIGNETTE_TEXT = ' The interstitial is Google\'s ad vignette: if Escape and a second click do not reach the file, open the page again without #google_vignette (browserNavigate to %s) and click the link there.';

    /** @var string The fragment of Google's ad interstitial */
    public const string GOOGLE_VIGNETTE_FRAGMENT = 'google_vignette';

    /**
     * @var string A click whose navigation had not answered when the wait ended (`%s` = the address, as page text): a
     *      download that begins later is named in the answer of the next browser action
     */
    public const string PENDING_CLICK_NAVIGATION_TEXT = 'The click requested %s, which had not answered when the wait ended; a download it starts later is named in the answer of the next browser action.';

    /** @var string A click whose navigation failed (`%1$s` = the address, as page text; `%2$s` = the browser's error) */
    public const string FAILED_CLICK_NAVIGATION_TEXT = 'The click\'s request of %1$s failed (%2$s).';

    /** @var string The address of the file a waiting page names (`%s` = the address, as page text) */
    public const string FILE_ADDRESS_OF_WAITING_PAGE_TEXT = 'The file\'s address appears to be %s — save it with saveWebFile.';

    /**
     * The line of a click with `download: true` that started no download. When the page only changed the fragment of its
     * address (`#google_vignette`) or a layer appeared over the whole viewport (the renderer's `overlay`), the click
     * opened an overlay (an ad interstitial) instead of the download: the line says so and names the next move. When
     * the renderer waited for the download (`downloadWait` `none`), the line says that no download started yet — on a
     * waiting page it may start later — and names the file's address when the page names one, and the address of a
     * navigation of the click that had not answered ({@see PENDING_CLICK_NAVIGATION_TEXT}) or failed
     * ({@see FAILED_CLICK_NAVIGATION_TEXT}). On Google's ad vignette the overlay line adds the page without the fragment
     * ({@see GOOGLE_VIGNETTE_TEXT}).
     */
    public function buildNoClickDownloadText(BrowserSessionAnswer $browserSessionAnswer, ?string $urlBeforeClick): string
    {
        $overlayParts = [];
        $newFragment = static::findFragmentOnlyChange($urlBeforeClick, $browserSessionAnswer->finalUrl);
        if ($newFragment !== null) {
            $overlayParts[] = 'the address changed only its fragment to ' . ToolResultUntrustedSegments::wrapSingleLine(static::UNTRUSTED_SOURCE, '#' . mb_substr($newFragment, 0, 80));
        }
        if ($browserSessionAnswer->overlayKind !== null) {
            $overlayParts[] = ($browserSessionAnswer->overlayKind === BrowserRendererContract::OVERLAY_KIND_IFRAME ? 'an iframe' : 'a layer')
                . ' now covers the page' . ($browserSessionAnswer->overlayElement !== null ? ' (' . ToolResultUntrustedSegments::wrapSingleLine(static::UNTRUSTED_SOURCE, $browserSessionAnswer->overlayElement) . ')' : '');
        }
        if ($overlayParts === []) {
            $browserClickDownloadWait = $browserSessionAnswer->clickDownloadWait;
            if ($browserClickDownloadWait === null || !$browserClickDownloadWait->startedNoDownload()) {
                return static::NO_CLICK_DOWNLOAD_TEXT;
            }
            $waitText = $browserClickDownloadWait->waitingPage === true
                ? static::NO_DOWNLOAD_YET_WAITING_PAGE_TEXT
                : sprintf(static::NO_DOWNLOAD_WITHIN_WAIT_TEXT, (int)round(($browserClickDownloadWait->waitedMs ?? 0) / 1000));
            if ($browserClickDownloadWait->fileUrl !== null) {
                $waitText .= ' ' . sprintf(static::FILE_ADDRESS_OF_WAITING_PAGE_TEXT, ToolResultUntrustedSegments::wrapSingleLine(static::UNTRUSTED_SOURCE, $browserClickDownloadWait->fileUrl));
            }
            if ($browserClickDownloadWait->pendingUrl !== null) {
                $waitText .= ' ' . sprintf(static::PENDING_CLICK_NAVIGATION_TEXT, ToolResultUntrustedSegments::wrapSingleLine(static::UNTRUSTED_SOURCE, $browserClickDownloadWait->pendingUrl));
            } elseif ($browserClickDownloadWait->failedUrl !== null) {
                $waitText .= ' ' . sprintf(static::FAILED_CLICK_NAVIGATION_TEXT, ToolResultUntrustedSegments::wrapSingleLine(static::UNTRUSTED_SOURCE, $browserClickDownloadWait->failedUrl), $browserClickDownloadWait->failure ?? 'no answer');
            }
            return $waitText;
        }
        $overlayText = sprintf(static::CLICK_OPENED_OVERLAY_TEXT, implode('; ', $overlayParts));
        if ($newFragment !== null && str_starts_with(strtolower($newFragment), static::GOOGLE_VIGNETTE_FRAGMENT)) {
            $pageUrlWithoutFragment = static::removeFragment((string)$browserSessionAnswer->finalUrl);
            if (preg_match('~^https?://~i', $pageUrlWithoutFragment) === 1) {
                $overlayText .= sprintf(static::GOOGLE_VIGNETTE_TEXT, ToolResultUntrustedSegments::wrapSingleLine(static::UNTRUSTED_SOURCE, mb_substr($pageUrlWithoutFragment, 0, 2048)));
            }
        }
        return $overlayText;
    }

    /** A URL without its fragment (`https://example.com/a#google_vignette` → `https://example.com/a`) */
    public static function removeFragment(string $url): string
    {
        $fragmentPosition = strpos($url, '#');
        return $fragmentPosition === false ? $url : substr($url, 0, $fragmentPosition);
    }

    /**
     * The new fragment when a URL changed only its fragment (`https://example.com/a` → `https://example.com/a#google_vignette`);
     * null when it changed otherwise, stayed the same or the new one has no fragment.
     */
    public static function findFragmentOnlyChange(?string $urlBefore, ?string $urlAfter): ?string
    {
        if ($urlBefore === null || $urlAfter === null || $urlBefore === $urlAfter) {
            return null;
        }
        $fragmentPosition = strpos($urlAfter, '#');
        if ($fragmentPosition === false) {
            return null;
        }
        $newFragment = substr($urlAfter, $fragmentPosition + 1);
        $beforeFragmentPosition = strpos($urlBefore, '#');
        $urlBeforeWithoutFragment = $beforeFragmentPosition === false ? $urlBefore : substr($urlBefore, 0, $beforeFragmentPosition);
        if ($newFragment === '' || substr($urlAfter, 0, $fragmentPosition) !== $urlBeforeWithoutFragment) {
            return null;
        }
        return $newFragment;
    }

    /** @var string The extensions of links a snapshot names in full: documents, archives, office files and media */
    public const string FILE_LINK_EXTENSIONS_PATTERN = 'pdf|zip|rar|7z|gz|tgz|tar|docx?|xlsx?|pptx?|odt|ods|odp|rtf|csv|epub|mp3|mp4|m4a|m4v|mov|webm|wav|ogg|avi|mkv';

    /**
     * Links of the page's own site to files (pdf, zip, office, media), which a snapshot shows as a path
     * (`→ /files/price.pdf`, `](/files/price.pdf)`), as full addresses: an address a result showed in full may be
     * saved without the operator's question (saveWebFile). Other paths stay as they are.
     */
    public function expandFileLinks(string $pageText, ?string $pageUrl): string
    {
        if ($pageUrl === null || preg_match('~^(https?)://([^/?#]+)~i', $pageUrl, $originMatches) !== 1) {
            return $pageText;
        }
        $origin = strtolower($originMatches[1]) . '://' . $originMatches[2];
        return (string)preg_replace(
            '~(→ |\]\()(/(?!/)[^\s)…]*\.(?:' . static::FILE_LINK_EXTENSIONS_PATTERN . ')(?:[?#][^\s)…]*)?)(?=$|[\s)])~imu',
            '$1' . str_replace(['\\', '$'], ['\\\\', '\\$'], $origin) . '$2',
            $pageText
        );
    }

    /**
     * Page text inside untrusted marks, cut to the answer limit.
     * @param string $pageText
     * @return string
     */
    public function wrapPageText(string $pageText): string
    {
        $maxCharacters = $this->getBrowserAccessService()->getMaxAnswerCharacters();
        if (mb_strlen($pageText) > $maxCharacters) {
            $pageText = mb_substr($pageText, 0, $maxCharacters) . "\n… (cut; use a ref, find or the cursor for the rest)";
        }
        return ToolResultUntrustedSegments::wrap(static::UNTRUSTED_SOURCE, $pageText);
    }

    protected function getBrowserAccessService(): BrowserAccessService
    {
        /** @var BrowserAccessService $browserAccessService */
        $browserAccessService = DDDService::instance()->getService(BrowserAccessService::class);
        return $browserAccessService;
    }
}
