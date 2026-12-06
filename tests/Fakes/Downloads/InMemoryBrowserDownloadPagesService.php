<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Downloads;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPage;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPages;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadPagesService;

/** The page rows of the job tests, without a database */
class InMemoryBrowserDownloadPagesService extends BrowserDownloadPagesService
{
    /** @var int[] The limit of every saved-pages lookup, in order */
    public array $findPagesInStatesCalls = [];

    public function __construct(public InMemoryBrowserDownloadRows $rows)
    {
    }

    public function findPageByUrlHash(int $browserDownloadId, string $urlHash): ?BrowserDownloadPage
    {
        foreach ($this->rows->pages as $browserDownloadPage) {
            if ((int)$browserDownloadPage->browserDownloadId === $browserDownloadId && $browserDownloadPage->urlHash === $urlHash) {
                return $browserDownloadPage;
            }
        }
        return null;
    }

    public function findNextOpenPage(BrowserDownload $browserDownload): ?BrowserDownloadPage
    {
        foreach ([BrowserDownloadPage::STATE_CAPTURED, BrowserDownloadPage::STATE_PENDING] as $state) {
            $candidates = [];
            foreach ($this->rows->pages as $browserDownloadPage) {
                if ((int)$browserDownloadPage->browserDownloadId === (int)$browserDownload->id && $browserDownloadPage->state === $state) {
                    $candidates[] = $browserDownloadPage;
                }
            }
            usort($candidates, [static::class, 'compareDepthThenId']);
            if ($candidates !== []) {
                return $candidates[0];
            }
        }
        return null;
    }

    public static function compareDepthThenId(BrowserDownloadPage $firstPage, BrowserDownloadPage $secondPage): int
    {
        return [(int)$firstPage->depth, (int)$firstPage->id] <=> [(int)$secondPage->depth, (int)$secondPage->id];
    }

    public function hasOtherPageWithTextHash(BrowserDownloadPage $browserDownloadPage, string $textHash): bool
    {
        foreach ($this->rows->pages as $otherPage) {
            if ((int)$otherPage->browserDownloadId === (int)$browserDownloadPage->browserDownloadId && $otherPage->textHash === $textHash
                && (int)$otherPage->id !== (int)$browserDownloadPage->id
            ) {
                return true;
            }
        }
        return false;
    }

    public function findPagesOfDownload(int $browserDownloadId, ?int $limit = null): BrowserDownloadPages
    {
        $browserDownloadPages = new BrowserDownloadPages();
        foreach ($this->rows->pages as $browserDownloadPage) {
            if ((int)$browserDownloadPage->browserDownloadId === $browserDownloadId) {
                $browserDownloadPages->add($browserDownloadPage);
            }
        }
        return $browserDownloadPages;
    }

    public function findPagesOfDownloadInStates(int $browserDownloadId, array $states, int $limit): BrowserDownloadPages
    {
        $this->findPagesInStatesCalls[] = $limit;
        $browserDownloadPages = new BrowserDownloadPages();
        foreach ($this->rows->pages as $browserDownloadPage) {
            if ((int)$browserDownloadPage->browserDownloadId === $browserDownloadId && in_array($browserDownloadPage->state, $states, true)
                && $browserDownloadPages->count() < $limit
            ) {
                $browserDownloadPages->add($browserDownloadPage);
            }
        }
        return $browserDownloadPages;
    }

    public function countPages(int $browserDownloadId, array $states = []): int
    {
        $count = 0;
        foreach ($this->rows->pages as $browserDownloadPage) {
            if ((int)$browserDownloadPage->browserDownloadId === $browserDownloadId && ($states === [] || in_array($browserDownloadPage->state, $states, true))) {
                $count++;
            }
        }
        return $count;
    }

    public function savePage(BrowserDownloadPage $browserDownloadPage): BrowserDownloadPage
    {
        $browserDownloadPage->id ??= $this->rows->nextId();
        $this->rows->pages[(int)$browserDownloadPage->id] = $browserDownloadPage;
        return $browserDownloadPage;
    }
}
