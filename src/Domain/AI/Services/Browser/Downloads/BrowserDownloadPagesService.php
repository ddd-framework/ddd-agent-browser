<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser\Downloads;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPage;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPages;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownloadPage;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownloadPages;
use DDD\Domain\Base\Services\EntitiesService;

/**
 * The page rows of download jobs. The job scopes every lookup (the tools check who may read a job); the worker and
 * the tools call these without row rights.
 *
 * @method BrowserDownloadPage find(int|string|null $entityId, bool $useEntityRegistrCache = true)
 * @method DBBrowserDownloadPage getEntityRepoClassInstance()
 * @method DBBrowserDownloadPages getEntitySetRepoClassInstance()
 */
class BrowserDownloadPagesService extends EntitiesService
{
    public const DEFAULT_ENTITY_CLASS = BrowserDownloadPage::class;

    /** The normalized form of a page URL (no fragment, lower-case scheme and host), the key of "each URL once" */
    public static function normalizePageUrl(string $url): string
    {
        $url = trim($url);
        $fragmentPosition = strpos($url, '#');
        if ($fragmentPosition !== false) {
            $url = substr($url, 0, $fragmentPosition);
        }
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ($scheme === '' || $host === '') {
            return $url;
        }
        $port = parse_url($url, PHP_URL_PORT);
        $path = (string)parse_url($url, PHP_URL_PATH);
        $query = (string)parse_url($url, PHP_URL_QUERY);
        return $scheme . '://' . $host . ($port !== null ? ':' . $port : '') . ($path !== '' ? $path : '/') . ($query !== '' ? '?' . $query : '');
    }

    /**
     * Adds a page row unless the job has the URL already (each normalized URL once). Answers the new row, or null.
     */
    public function addPageUnlessKnown(BrowserDownload $browserDownload, string $url, int $depth): ?BrowserDownloadPage
    {
        $normalizedUrl = static::normalizePageUrl($url);
        $urlHash = hash('sha256', $normalizedUrl);
        if ($this->findPageByUrlHash((int)$browserDownload->id, $urlHash) !== null) {
            return null;
        }
        $browserDownloadPage = BrowserDownloadPage::newInstance();
        $browserDownloadPage->browserDownloadId = (int)$browserDownload->id;
        $browserDownloadPage->accountId = $browserDownload->accountId;
        $browserDownloadPage->url = mb_substr($normalizedUrl, 0, 2048);
        $browserDownloadPage->urlHash = $urlHash;
        $browserDownloadPage->depth = $depth;
        $browserDownloadPage->state = BrowserDownloadPage::STATE_PENDING;
        return $this->savePage($browserDownloadPage);
    }

    public function findPageByUrlHash(int $browserDownloadId, string $urlHash): ?BrowserDownloadPage
    {
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder();
        $baseModelAlias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$baseModelAlias}.browserDownloadId = :browserDownloadId")
            ->andWhere("{$baseModelAlias}.urlHash = :urlHash")
            ->setParameter('browserDownloadId', $browserDownloadId)
            ->setParameter('urlHash', $urlHash)
            ->setMaxResults(1);
        return $repoClass->find($queryBuilder, false);
    }

    /** The next open page of the job (a captured page before a pending one: its files come first), breadth first */
    public function findNextOpenPage(BrowserDownload $browserDownload): ?BrowserDownloadPage
    {
        foreach ([BrowserDownloadPage::STATE_CAPTURED, BrowserDownloadPage::STATE_PENDING] as $state) {
            $repoClass = $this->getEntityRepoClassInstance();
            $queryBuilder = $repoClass::createQueryBuilder();
            $baseModelAlias = $repoClass::getBaseModelAlias();
            $queryBuilder->andWhere("{$baseModelAlias}.browserDownloadId = :browserDownloadId")
                ->andWhere("{$baseModelAlias}.state = :state")
                ->setParameter('browserDownloadId', (int)$browserDownload->id)
                ->setParameter('state', $state)
                ->orderBy("{$baseModelAlias}.depth", 'ASC')
                ->addOrderBy("{$baseModelAlias}.id", 'ASC')
                ->setMaxResults(1);
            $browserDownloadPage = $repoClass->find($queryBuilder, false);
            if ($browserDownloadPage instanceof BrowserDownloadPage) {
                return $browserDownloadPage;
            }
        }
        return null;
    }

    /** Whether another page of the job has the same text (the loop guard of a site) */
    public function hasOtherPageWithTextHash(BrowserDownloadPage $browserDownloadPage, string $textHash): bool
    {
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $baseModelAlias = $repoClass::getBaseModelAlias();
        $queryBuilder->select("COUNT({$baseModelAlias}.id)")
            ->andWhere("{$baseModelAlias}.browserDownloadId = :browserDownloadId")
            ->andWhere("{$baseModelAlias}.textHash = :textHash")
            ->andWhere("{$baseModelAlias}.id <> :pageId")
            ->setParameter('browserDownloadId', (int)$browserDownloadPage->browserDownloadId)
            ->setParameter('textHash', $textHash)
            ->setParameter('pageId', (int)$browserDownloadPage->id);
        return (int)$queryBuilder->getQuery()->getSingleScalarResult() > 0;
    }

    /** The pages of a job in order (for `site.json` and the answers) */
    public function findPagesOfDownload(int $browserDownloadId, ?int $limit = null): BrowserDownloadPages
    {
        $setRepoClass = $this->getEntitySetRepoClassInstance();
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder();
        $baseModelAlias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$baseModelAlias}.browserDownloadId = :browserDownloadId")
            ->setParameter('browserDownloadId', $browserDownloadId)
            ->orderBy("{$baseModelAlias}.id", 'ASC');
        if ($limit !== null) {
            $queryBuilder->setMaxResults($limit);
        }
        return $setRepoClass->find($queryBuilder, false);
    }

    /**
     * The job's pages in the given states in order, at most `$limit` (the saved pages an answer lists)
     * @param string[] $states
     */
    public function findPagesOfDownloadInStates(int $browserDownloadId, array $states, int $limit): BrowserDownloadPages
    {
        $setRepoClass = $this->getEntitySetRepoClassInstance();
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder();
        $baseModelAlias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$baseModelAlias}.browserDownloadId = :browserDownloadId")
            ->andWhere("{$baseModelAlias}.state IN (:states)")
            ->setParameter('browserDownloadId', $browserDownloadId)
            ->setParameter('states', $states)
            ->orderBy("{$baseModelAlias}.id", 'ASC')
            ->setMaxResults(max(1, $limit));
        return $setRepoClass->find($queryBuilder, false);
    }

    /**
     * Counts the job's pages, all or in the given states.
     * @param string[] $states
     */
    public function countPages(int $browserDownloadId, array $states = []): int
    {
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $baseModelAlias = $repoClass::getBaseModelAlias();
        $queryBuilder->select("COUNT({$baseModelAlias}.id)")
            ->andWhere("{$baseModelAlias}.browserDownloadId = :browserDownloadId")
            ->setParameter('browserDownloadId', $browserDownloadId);
        if ($states !== []) {
            $queryBuilder->andWhere("{$baseModelAlias}.state IN (:states)")->setParameter('states', $states);
        }
        return (int)$queryBuilder->getQuery()->getSingleScalarResult();
    }

    public function savePage(BrowserDownloadPage $browserDownloadPage): BrowserDownloadPage
    {
        /** @var BrowserDownloadPage $savedPage */
        $savedPage = $browserDownloadPage->update();
        return $savedPage;
    }
}
