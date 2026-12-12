<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser\Downloads;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFiles;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPages;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloads;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownload;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownloadFile;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownloadFiles;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownloads;
use DDD\Infrastructure\Exceptions\ConflictException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * The download jobs for an admin screen: the jobs newest first (by state, conversation or account), one job with its
 * pages, its files (by state), and stopping or resuming a job. The rows' rights apply (a reader of every browser row,
 * {@see \DDD\Domain\AI\Services\Browser\BrowserAccessService::isAccountReaderOfAllBrowserRows()}, sees every job, an
 * account its own). URLs, titles, names and reasons are third-party text: a screen shows them as text only.
 */
class BrowserDownloadsAdminService extends Service
{
    public const int DEFAULT_LIMIT = 50;

    public const int MAX_LIMIT = 200;

    /** @var int The pages one job answers at most (a site has more: its site.json lists all) */
    public const int MAX_PAGES = 500;

    public function findDownloads(?string $state, ?int $conversationId, ?int $accountId, int $limit, int $offset): BrowserDownloads
    {
        $queryBuilder = DBBrowserDownloads::createQueryBuilder();
        $baseModelAlias = DBBrowserDownload::getBaseModelAlias();
        if ($state !== null && in_array($state, BrowserDownload::STATES, true)) {
            $queryBuilder->andWhere("{$baseModelAlias}.state = :browserDownloadState")->setParameter('browserDownloadState', $state);
        }
        if ($conversationId !== null) {
            $queryBuilder->andWhere("{$baseModelAlias}.conversationId = :browserDownloadConversationId")->setParameter('browserDownloadConversationId', $conversationId);
        }
        if ($accountId !== null) {
            $queryBuilder->andWhere("{$baseModelAlias}.accountId = :browserDownloadAccountId")->setParameter('browserDownloadAccountId', $accountId);
        }
        $queryBuilder->orderBy("{$baseModelAlias}.id", 'DESC')
            ->setFirstResult(max(0, $offset))
            ->setMaxResults($this->normalizeLimit($limit) + 1);
        return (new DBBrowserDownloads())->find($queryBuilder);
    }

    /**
     * @throws NotFoundException
     */
    public function findDownload(int $browserDownloadId): BrowserDownload
    {
        $browserDownload = $this->getBrowserDownloadsService()->find($browserDownloadId);
        if (!$browserDownload instanceof BrowserDownload) {
            throw new NotFoundException('No download job ' . $browserDownloadId);
        }
        return $browserDownload;
    }

    public function findPagesOfDownload(BrowserDownload $browserDownload): BrowserDownloadPages
    {
        /** @var BrowserDownloadPagesService $browserDownloadPagesService */
        $browserDownloadPagesService = DDDService::instance()->getService(BrowserDownloadPagesService::class);
        return $browserDownloadPagesService->findPagesOfDownload((int)$browserDownload->id, static::MAX_PAGES);
    }

    /** The files of a job (of one page, in one state), in order */
    public function findFilesOfDownload(BrowserDownload $browserDownload, ?int $browserDownloadPageId, ?string $state, int $limit, int $offset): BrowserDownloadFiles
    {
        $queryBuilder = DBBrowserDownloadFiles::createQueryBuilder();
        $baseModelAlias = DBBrowserDownloadFile::getBaseModelAlias();
        $queryBuilder->andWhere("{$baseModelAlias}.browserDownloadId = :browserDownloadId")->setParameter('browserDownloadId', (int)$browserDownload->id);
        if ($browserDownloadPageId !== null) {
            $queryBuilder->andWhere("{$baseModelAlias}.browserDownloadPageId = :browserDownloadPageId")->setParameter('browserDownloadPageId', $browserDownloadPageId);
        }
        if ($state !== null && in_array($state, BrowserDownloadFile::STATES, true)) {
            $queryBuilder->andWhere("{$baseModelAlias}.state = :browserDownloadFileState")->setParameter('browserDownloadFileState', $state);
        }
        $queryBuilder->orderBy("{$baseModelAlias}.id", 'ASC')
            ->setFirstResult(max(0, $offset))
            ->setMaxResults($this->normalizeLimit($limit) + 1);
        return (new DBBrowserDownloadFiles())->find($queryBuilder);
    }

    /**
     * Stops a running job (what is stored stays). Beside ddd-agents its background job ends CANCELLED and the
     * conversation is notified without being woken ({@see BrowserDownloadsService::stopJobByAdministrator()}).
     * @throws ConflictException the job is not running
     */
    public function stopDownload(BrowserDownload $browserDownload): BrowserDownload
    {
        if (!$browserDownload->isRunning()) {
            throw new ConflictException('The download job is not running.');
        }
        return $this->getBrowserDownloadsService()->stopJobByAdministrator($browserDownload);
    }

    /**
     * Resumes a stopped or stalled job where it stood, starts its background job of the conversation (beside
     * ddd-agents) and queues its next worker run ({@see BrowserDownloadsService::resumeJobByAdministrator()}).
     * @throws ConflictException the job is neither stopped nor stalled, or its background job was refused
     */
    public function resumeDownload(BrowserDownload $browserDownload): BrowserDownload
    {
        if (!in_array($browserDownload->state, [BrowserDownload::STATE_STOPPED, BrowserDownload::STATE_STALLED], true)) {
            throw new ConflictException('Only a stopped or stalled download job can be resumed.');
        }
        return $this->getBrowserDownloadsService()->resumeJobByAdministrator($browserDownload);
    }

    /** A further page exists; the probe row beyond the limit is removed from the set */
    public function hasMoreThan(BrowserDownloads|BrowserDownloadFiles $objectSet, int $limit): bool
    {
        $normalizedLimit = $this->normalizeLimit($limit);
        $elements = array_values($objectSet->getElements());
        if (count($elements) <= $normalizedLimit) {
            return false;
        }
        $objectSet->remove($elements[count($elements) - 1]);
        return true;
    }

    public function normalizeLimit(int $limit): int
    {
        return max(1, min($limit > 0 ? $limit : static::DEFAULT_LIMIT, static::MAX_LIMIT));
    }

    protected function getBrowserDownloadsService(): BrowserDownloadsService
    {
        /** @var BrowserDownloadsService $browserDownloadsService */
        $browserDownloadsService = DDDService::instance()->getService(BrowserDownloadsService::class);
        return $browserDownloadsService;
    }
}
