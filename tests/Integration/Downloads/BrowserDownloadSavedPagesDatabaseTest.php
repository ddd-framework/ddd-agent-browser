<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Integration\Downloads;

use DDD\Domain\AI\Entities\Browser\Captures\BrowserCaptureFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadFile;
use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownloadPage;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownloadFileModel;
use DDD\Domain\AI\Repo\DB\Browser\Downloads\DBBrowserDownloadPageModel;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadFilesService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadPagesService;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Domain\Common\Entities\Roles\Role;
use DDD\Domain\Common\Entities\Roles\Roles;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\Browser\Integration\Support\BrowserDatabaseTestCase;

/**
 * The two lookups of the saved pages an answer lists, on MariaDB and PostgreSQL: the pages of a job in the saved
 * states, in order and limited; the files of those pages in the page-folder roles only.
 */
class BrowserDownloadSavedPagesDatabaseTest extends BrowserDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->insertRootConversation();
    }

    public function testTheSavedPagesOfAJobAreFoundInOrderAndLimited(): void
    {
        $browserDownload = $this->insertDownload();
        $otherDownload = $this->insertDownload();
        $pageIds = [];
        foreach ([BrowserDownloadPage::STATE_DONE, BrowserDownloadPage::STATE_FAILED, BrowserDownloadPage::STATE_REPEATED, BrowserDownloadPage::STATE_DONE, BrowserDownloadPage::STATE_DONE] as $pageNumber => $pageState) {
            $pageIds[] = $this->insertPage((int)$browserDownload->id, $pageNumber, $pageState);
        }
        $this->insertPage((int)$otherDownload->id, 99, BrowserDownloadPage::STATE_DONE);
        /** @var BrowserDownloadPagesService $browserDownloadPagesService */
        $browserDownloadPagesService = DDDService::instance()->getService(BrowserDownloadPagesService::class);

        // as the tools read them: for the operator who runs the job (the rows carry the account)
        $this->authenticateOperator();
        $savedPages = $browserDownloadPagesService->findPagesOfDownloadInStates((int)$browserDownload->id, [BrowserDownloadPage::STATE_DONE, BrowserDownloadPage::STATE_REPEATED], 3);

        self::assertSame([$pageIds[0], $pageIds[2], $pageIds[3]], array_map(static fn (BrowserDownloadPage $browserDownloadPage): int => (int)$browserDownloadPage->id, $savedPages->getElements()));
    }

    public function testTheFilesOfThePagesAreFoundInThePageFolderRolesOnly(): void
    {
        $browserDownload = $this->insertDownload();
        $firstPageId = $this->insertPage((int)$browserDownload->id, 1, BrowserDownloadPage::STATE_DONE);
        $secondPageId = $this->insertPage((int)$browserDownload->id, 2, BrowserDownloadPage::STATE_DONE);
        $thirdPageId = $this->insertPage((int)$browserDownload->id, 3, BrowserDownloadPage::STATE_DONE);
        $manifestFileId = $this->insertFile((int)$browserDownload->id, $firstPageId, BrowserDownloadFile::ROLE_MANIFEST, 'manifest.json');
        $this->insertFile((int)$browserDownload->id, $firstPageId, BrowserCaptureFile::ROLE_IMAGE, 'photo.png');
        $htmlFileId = $this->insertFile((int)$browserDownload->id, $secondPageId, BrowserCaptureFile::ROLE_HTML, 'page.html');
        $this->insertFile((int)$browserDownload->id, $thirdPageId, BrowserDownloadFile::ROLE_TEXT, 'page.md');
        /** @var BrowserDownloadFilesService $browserDownloadFilesService */
        $browserDownloadFilesService = DDDService::instance()->getService(BrowserDownloadFilesService::class);

        $this->authenticateOperator();
        $pageFolderFiles = $browserDownloadFilesService->findFilesOfPagesWithRoles((int)$browserDownload->id, [$firstPageId, $secondPageId], BrowserDownloadFile::PAGE_FOLDER_ROLES);

        self::assertSame([$manifestFileId, $htmlFileId], array_map(static fn (BrowserDownloadFile $browserDownloadFile): int => (int)$browserDownloadFile->id, $pageFolderFiles->getElements()));
        self::assertSame(0, $browserDownloadFilesService->findFilesOfPagesWithRoles((int)$browserDownload->id, [], BrowserDownloadFile::PAGE_FOLDER_ROLES)->count());
    }

    /** The operator of the downloads as the authenticated account, without the admin role (the read rights apply) */
    protected function authenticateOperator(): void
    {
        $role = new Role();
        $role->setName('USER');
        $roles = new Roles();
        $roles->add($role);
        $account = new Account();
        $account->id = self::ACCOUNT_ID;
        $account->roles = $roles;
        AuthService::instance()->setAccount($account);
    }

    protected function insertPage(int $browserDownloadId, int $pageNumber, string $pageState): int
    {
        $this->insertRow(DBBrowserDownloadPageModel::getTableName(), [
            'browserDownloadId' => $browserDownloadId,
            'accountId' => self::ACCOUNT_ID,
            'url' => 'https://example.com/p' . $pageNumber,
            'urlHash' => hash('sha256', $browserDownloadId . '/p' . $pageNumber),
            'depth' => 0,
            'state' => $pageState,
            'folderPath' => 'web/example.com/pages/p' . $pageNumber,
        ]);
        return (int)$this->getDatabaseConnection()->fetchOne('SELECT MAX(' . $this->getSqlDialect()->quote('id') . ') FROM ' . $this->getSqlDialect()->quote(DBBrowserDownloadPageModel::getTableName()));
    }

    protected function insertFile(int $browserDownloadId, int $browserDownloadPageId, string $role, string $name): int
    {
        $this->insertRow(DBBrowserDownloadFileModel::getTableName(), [
            'browserDownloadId' => $browserDownloadId,
            'browserDownloadPageId' => $browserDownloadPageId,
            'accountId' => self::ACCOUNT_ID,
            'role' => $role,
            'name' => $name,
            'state' => BrowserDownloadFile::STATE_STORED,
            'drivePath' => 'web/example.com/pages/' . $name,
        ]);
        return (int)$this->getDatabaseConnection()->fetchOne('SELECT MAX(' . $this->getSqlDialect()->quote('id') . ') FROM ' . $this->getSqlDialect()->quote(DBBrowserDownloadFileModel::getTableName()));
    }
}
