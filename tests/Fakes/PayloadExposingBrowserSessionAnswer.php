<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes;

use DDD\Domain\AI\Entities\Browser\Sessions\BrowserSessionRequest;
use DDD\Domain\AI\Repo\Argus\Browser\Sessions\ArgusBrowserSessionAnswer;

/** The package's session call with its load payload readable, without sending it */
class PayloadExposingBrowserSessionAnswer extends ArgusBrowserSessionAnswer
{
    /**
     * @param BrowserSessionRequest $browserSessionRequest
     * @param string|null $callerToken
     * @param array<string, string> $extraHeaders
     * @return array<string, string> The headers of the load payload
     */
    public function findHeadersOfPayload(BrowserSessionRequest $browserSessionRequest, ?string $callerToken, array $extraHeaders): array
    {
        $this->browserSessionRequest = $browserSessionRequest;
        $this->callerToken = $callerToken;
        $this->extraHeaders = $extraHeaders;
        return $this->getLoadPayload()['headers'];
    }

    /**
     * @param BrowserSessionRequest $browserSessionRequest
     * @return array<string, mixed> The JSON body the call would send
     */
    public function findBodyOfPayload(BrowserSessionRequest $browserSessionRequest): array
    {
        $this->browserSessionRequest = $browserSessionRequest;
        return $this->getLoadPayload()['body'];
    }
}
