<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes\Downloads;

use DDD\Domain\AI\Entities\Browser\Downloads\BrowserDownload;
use DDD\Domain\Base\Repo\DatabaseRepoEntity;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Infrastructure\Services\AuthService;

/**
 * The jobs service of the operator tests: operators by account id instead of the accounts table, and a slice that only
 * records the row rights and the signed-in account it ran with. A job without `accountId` takes the real lookup.
 */
class OperatorBrowserDownloadsService extends WiredBrowserDownloadsService
{
    /** @var Account[] The operators that resolve, by account id */
    public array $operatorAccountsById = [];

    /** @var bool[] Whether row rights applied in each slice */
    public array $rightsDuringSlices = [];

    /** @var int[] The signed-in account of each slice */
    public array $accountIdsDuringSlices = [];

    /** @var array<int|null> The tool call window each slice ran with */
    public array $toolCallWindowsDuringSlices = [];

    public function runJob(BrowserDownload $browserDownload, int $seconds, bool $queueRest = true, bool $isWorkerRun = false, ?int $toolCallWindowEndsAt = null): BrowserDownload
    {
        $this->toolCallWindowsDuringSlices[] = $toolCallWindowEndsAt;
        $this->rightsDuringSlices[] = DatabaseRepoEntity::getApplyRightsRestrictions();
        $this->accountIdsDuringSlices[] = (int)(AuthService::instance()->getAccount()?->id ?? 0);
        return $browserDownload;
    }

    protected function findOperatorAccount(BrowserDownload $browserDownload): ?Account
    {
        $accountId = (int)($browserDownload->accountId ?? 0);
        if ($accountId <= 0) {
            return parent::findOperatorAccount($browserDownload);
        }
        return $this->operatorAccountsById[$accountId] ?? null;
    }

    protected function closeRendererSession(BrowserDownload $browserDownload): void
    {
    }
}
