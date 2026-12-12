<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes;

use DDD\Domain\AI\Services\Conversations\Rights\AgentAccountRightsService;
use DDD\Domain\Common\Entities\Accounts\Account;

/** A host's rule for who reads every agent row: exactly the listed accounts, whatever their roles */
class ListedReadersAgentAccountRightsService extends AgentAccountRightsService
{
    /** @var int[] The accounts that read every agent row */
    public array $readerAccountIds = [];

    public function isAccountReaderOfAllAgentRows(Account $account): bool
    {
        return in_array((int)$account->id, $this->readerAccountIds, true);
    }
}
