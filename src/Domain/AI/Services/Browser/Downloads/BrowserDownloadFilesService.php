<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser\Downloads;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFiles;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownloadFile;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownloadFiles;
use DDD\Domain\Base\Services\EntitiesService;

/**
 * The file rows of download jobs. The job scopes every lookup (the tools check who may read a job); the worker and
 * the tools call these without row rights.
 *
 * @method BrowserDownloadFile find(int|string|null $entityId, bool $useEntityRegistrCache = true)
 * @method DBBrowserDownloadFile getEntityRepoClassInstance()
 * @method DBBrowserDownloadFiles getEntitySetRepoClassInstance()
 */
class BrowserDownloadFilesService extends EntitiesService
{
    public const DEFAULT_ENTITY_CLASS = BrowserDownloadFile::class;

    /** Adds a file row (state PENDING) */
    public function addFile(BrowserDownloadFile $browserDownloadFile): BrowserDownloadFile
    {
        $browserDownloadFile->state ??= BrowserDownloadFile::STATE_PENDING;
        return $this->saveFile($browserDownloadFile);
    }

    /** The open files of a page (null page: the files of a file job), held ones first, in order */
    public function findOpenFiles(int $browserDownloadId, ?int $browserDownloadPageId, int $limit): BrowserDownloadFiles
    {
        $setRepoClass = $this->getEntitySetRepoClassInstance();
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder();
        $baseModelAlias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$baseModelAlias}.browserDownloadId = :browserDownloadId")
            ->andWhere("{$baseModelAlias}.state IN (:openStates)")
            ->setParameter('browserDownloadId', $browserDownloadId)
            ->setParameter('openStates', [BrowserDownloadFile::STATE_PENDING, BrowserDownloadFile::STATE_TRANSFERRING])
            ->orderBy("{$baseModelAlias}.isHeld", 'DESC')
            ->addOrderBy("{$baseModelAlias}.id", 'ASC')
            ->setMaxResults(max(1, $limit));
        if ($browserDownloadPageId === null) {
            $queryBuilder->andWhere("{$baseModelAlias}.browserDownloadPageId IS NULL");
        } else {
            $queryBuilder->andWhere("{$baseModelAlias}.browserDownloadPageId = :browserDownloadPageId")
                ->setParameter('browserDownloadPageId', $browserDownloadPageId);
        }
        return $setRepoClass->find($queryBuilder, false);
    }

    /** Every file of a page (null: of the job), in order */
    public function findFiles(int $browserDownloadId, ?int $browserDownloadPageId = null, ?int $limit = null): BrowserDownloadFiles
    {
        $setRepoClass = $this->getEntitySetRepoClassInstance();
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder();
        $baseModelAlias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$baseModelAlias}.browserDownloadId = :browserDownloadId")
            ->setParameter('browserDownloadId', $browserDownloadId)
            ->orderBy("{$baseModelAlias}.id", 'ASC');
        if ($browserDownloadPageId !== null) {
            $queryBuilder->andWhere("{$baseModelAlias}.browserDownloadPageId = :browserDownloadPageId")
                ->setParameter('browserDownloadPageId', $browserDownloadPageId);
        }
        if ($limit !== null) {
            $queryBuilder->setMaxResults($limit);
        }
        return $setRepoClass->find($queryBuilder, false);
    }

    /**
     * The files of the given pages with one of the given roles, in order (the files of the page folders an answer
     * names: page.html, screenshots, page.md, manifest.json); empty without pages
     * @param int[] $browserDownloadPageIds
     * @param string[] $roles
     */
    public function findFilesOfPagesWithRoles(int $browserDownloadId, array $browserDownloadPageIds, array $roles): BrowserDownloadFiles
    {
        if ($browserDownloadPageIds === [] || $roles === []) {
            return new BrowserDownloadFiles();
        }
        $setRepoClass = $this->getEntitySetRepoClassInstance();
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder();
        $baseModelAlias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$baseModelAlias}.browserDownloadId = :browserDownloadId")
            ->andWhere("{$baseModelAlias}.browserDownloadPageId IN (:browserDownloadPageIds)")
            ->andWhere("{$baseModelAlias}.role IN (:roles)")
            ->setParameter('browserDownloadId', $browserDownloadId)
            ->setParameter('browserDownloadPageIds', array_values($browserDownloadPageIds))
            ->setParameter('roles', array_values($roles))
            ->orderBy("{$baseModelAlias}.id", 'ASC');
        return $setRepoClass->find($queryBuilder, false);
    }

    /** A file of the job that holds these bytes in the drive already (stored, or a duplicate pointing at one) */
    public function findStoredFileBySha256(int $browserDownloadId, string $sha256, int $exceptFileId = 0): ?BrowserDownloadFile
    {
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder();
        $baseModelAlias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$baseModelAlias}.browserDownloadId = :browserDownloadId")
            ->andWhere("{$baseModelAlias}.sha256 = :sha256")
            ->andWhere("{$baseModelAlias}.state IN (:storedStates)")
            ->andWhere("{$baseModelAlias}.id <> :exceptFileId")
            ->setParameter('browserDownloadId', $browserDownloadId)
            ->setParameter('sha256', $sha256)
            ->setParameter('storedStates', BrowserDownloadFile::STORED_STATES)
            ->setParameter('exceptFileId', $exceptFileId)
            ->orderBy("{$baseModelAlias}.id", 'ASC')
            ->setMaxResults(1);
        return $repoClass->find($queryBuilder, false);
    }

    /** A file of the job from this URL that is stored (the same asset on another page of a site is not fetched again) */
    public function findStoredFileBySourceUrl(int $browserDownloadId, string $sourceUrl): ?BrowserDownloadFile
    {
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder();
        $baseModelAlias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$baseModelAlias}.browserDownloadId = :browserDownloadId")
            ->andWhere("{$baseModelAlias}.sourceUrl = :sourceUrl")
            ->andWhere("{$baseModelAlias}.state IN (:storedStates)")
            ->setParameter('browserDownloadId', $browserDownloadId)
            ->setParameter('sourceUrl', $sourceUrl)
            ->setParameter('storedStates', BrowserDownloadFile::STORED_STATES)
            ->orderBy("{$baseModelAlias}.id", 'ASC')
            ->setMaxResults(1);
        return $repoClass->find($queryBuilder, false);
    }

    /**
     * Counts the job's files, all or in the given states.
     * @param string[] $states
     */
    public function countFiles(int $browserDownloadId, array $states = []): int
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

    /** Bytes the job stored (stored files, also those whose scan is pending; duplicates take no new bytes) */
    public function sumStoredBytes(int $browserDownloadId): int
    {
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $baseModelAlias = $repoClass::getBaseModelAlias();
        $queryBuilder->select("COALESCE(SUM({$baseModelAlias}.sizeBytes), 0)")
            ->andWhere("{$baseModelAlias}.browserDownloadId = :browserDownloadId")
            ->andWhere("{$baseModelAlias}.state IN (:storedStates)")
            ->setParameter('browserDownloadId', $browserDownloadId)
            ->setParameter('storedStates', BrowserDownloadFile::STORED_STATES);
        return (int)$queryBuilder->getQuery()->getSingleScalarResult();
    }

    /** The job's files in one state, oldest first (the rows whose scan is pending, asked again) */
    public function findFilesInState(int $browserDownloadId, string $state, int $limit): BrowserDownloadFiles
    {
        $setRepoClass = $this->getEntitySetRepoClassInstance();
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder();
        $baseModelAlias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$baseModelAlias}.browserDownloadId = :browserDownloadId")
            ->andWhere("{$baseModelAlias}.state = :state")
            ->setParameter('browserDownloadId', $browserDownloadId)
            ->setParameter('state', $state)
            ->orderBy("{$baseModelAlias}.id", 'ASC')
            ->setMaxResults(max(1, $limit));
        $browserDownloadFiles = $setRepoClass->find($queryBuilder, false);
        return $browserDownloadFiles instanceof BrowserDownloadFiles ? $browserDownloadFiles : new BrowserDownloadFiles();
    }

    public function saveFile(BrowserDownloadFile $browserDownloadFile): BrowserDownloadFile
    {
        /** @var BrowserDownloadFile $savedFile */
        $savedFile = $browserDownloadFile->update();
        return $savedFile;
    }
}
