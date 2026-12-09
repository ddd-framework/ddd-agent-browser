<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser\Downloads;

use DDD\Domain\AI\Entities\Browser\Files\BrowserFetchedFile;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFetchFailureCause;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFetchStreamWriter;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Services\Browser\BrowserRendererService;
use DDD\Tests\Browser\Fakes\Downloads\LocalFetchBrowserRendererService;
use PHPUnit\Framework\TestCase;

/**
 * `fetchToFile` over real curl against a stub renderer (php -S): the body goes to the file in chunks (memory stays
 * flat for 64 MB), a stream continues at its offset, a short stream is not complete, a JSON outcome carries its reason.
 */
class BrowserFetchToFileTest extends TestCase
{
    /** @var resource|null */
    protected static mixed $stubProcess = null;

    protected static int $stubPort = 0;

    protected string $targetPath;

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        static::$stubPort = (int)substr((string)stream_socket_get_name($socket, false), strrpos((string)stream_socket_get_name($socket, false), ':') + 1);
        fclose($socket);
        $routerPath = dirname(__DIR__, 3) . '/Fixtures/FetchStub/router.php';
        static::$stubProcess = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . static::$stubPort, $routerPath], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $connection = @fsockopen('127.0.0.1', static::$stubPort);
            if ($connection !== false) {
                fclose($connection);
                return;
            }
            usleep(100000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(static::$stubProcess)) {
            proc_terminate(static::$stubProcess);
            proc_close(static::$stubProcess);
        }
    }

    protected function setUp(): void
    {
        $this->targetPath = rtrim(sys_get_temp_dir(), '/') . '/browser-fetch-test-' . getmypid() . '.part';
        @unlink($this->targetPath);
    }

    protected function tearDown(): void
    {
        @unlink($this->targetPath);
    }

    public function testALargeStreamGoesToTheFileWithFlatMemory(): void
    {
        $memoryBefore = memory_get_usage();
        memory_reset_peak_usage();

        $browserFetchedFile = $this->createRenderer()->fetchToFile('https://www.example.com/big', 0, $this->targetPath, 60, 10, null, 100 * 1048576);

        self::assertSame(BrowserRendererContract::REASON_OK, $browserFetchedFile->reason);
        self::assertTrue($browserFetchedFile->isComplete);
        self::assertSame(64 * 1048576, $browserFetchedFile->bytesWritten);
        self::assertSame(64 * 1048576, filesize($this->targetPath));
        self::assertSame('application/zip', $browserFetchedFile->claimedContentType);
        self::assertSame('https://www.example.com/big', $browserFetchedFile->finalUrl);
        self::assertLessThan(8 * 1048576, memory_get_peak_usage() - $memoryBefore, 'the body never sits in memory');
    }

    public function testAStreamContinuesAtItsOffset(): void
    {
        file_put_contents($this->targetPath, str_repeat('a', 60 * 1048576));

        $browserFetchedFile = $this->createRenderer()->fetchToFile('https://www.example.com/big', 60 * 1048576, $this->targetPath, 60, 10, null, 100 * 1048576);

        self::assertTrue($browserFetchedFile->isComplete);
        self::assertSame(4 * 1048576, $browserFetchedFile->bytesWritten, 'only the rest is sent');
        self::assertSame(206, $browserFetchedFile->statusCode);
        clearstatcache();
        self::assertSame(64 * 1048576, filesize($this->targetPath), 'appended, not overwritten');
    }

    public function testAShortStreamIsNotComplete(): void
    {
        $browserFetchedFile = $this->createRenderer()->fetchToFile('https://www.example.com/short', 0, $this->targetPath, 60, 10);

        self::assertSame(BrowserRendererContract::REASON_OK, $browserFetchedFile->reason);
        self::assertFalse($browserFetchedFile->isComplete);
        self::assertSame(1048576, $browserFetchedFile->bytesWritten);
        self::assertSame(2 * 1048576, $browserFetchedFile->totalSize);
        self::assertNotNull($browserFetchedFile->interruption);
    }

    public function testAJsonOutcomeCarriesTheReason(): void
    {
        $browserFetchedFile = $this->createRenderer()->fetchToFile('https://www.example.com/missing', 0, $this->targetPath, 60, 10);

        self::assertSame(BrowserRendererContract::REASON_HTTP_ERROR, $browserFetchedFile->reason);
        self::assertSame(404, $browserFetchedFile->statusCode);
        self::assertSame(0, $browserFetchedFile->bytesWritten);
        self::assertSame(0, filesize($this->targetPath), 'nothing of the JSON lands in the file');
    }

    public function testTheCapIsSentAndAFileAnnouncedOverItIsTooLarge(): void
    {
        $browserFetchedFile = $this->createRenderer()->fetchToFile('https://www.example.com/announced', 0, $this->targetPath, 60, 10, null, 5 * 1048576);

        self::assertSame(5 * 1048576, json_decode((string)file_get_contents(sys_get_temp_dir() . '/browser-fetch-stub-last-request.json'))->maxBytes, 'maxBytes goes to the renderer');
        self::assertSame(BrowserFetchedFile::REASON_TOO_LARGE, $browserFetchedFile->reason);
        self::assertSame(104857600, $browserFetchedFile->totalSize);
        self::assertSame('TOO_LARGE (the file is larger than the cap per download)', $browserFetchedFile->describeFailure(), 'the sentence of a click download over its cap');
    }

    public function testTheDownloadCapIsTheDefaultOfTheCap(): void
    {
        $this->createRenderer()->fetchToFile('https://www.example.com/missing', 0, $this->targetPath, 60, 10);

        self::assertSame(BrowserRendererService::DEFAULT_MAX_DOWNLOAD_BYTES, json_decode((string)file_get_contents(sys_get_temp_dir() . '/browser-fetch-stub-last-request.json'))->maxBytes);
    }

    public function testAStreamTheRendererCutAtTheCapIsTooLarge(): void
    {
        $browserFetchedFile = $this->createRenderer()->fetchToFile('https://www.example.com/unsized', 0, $this->targetPath, 60, 10, null, 3 * 1048576);

        self::assertSame(BrowserFetchedFile::REASON_TOO_LARGE, $browserFetchedFile->reason);
        self::assertFalse($browserFetchedFile->isComplete);
        self::assertSame(3 * 1048576, $browserFetchedFile->maxBytes);
    }

    public function testAStreamOfExactlyTheCapWithoutASizeIsTooLargeEvenWhenItEndsCleanly(): void
    {
        // a proxy between PHP and the renderer may end the renderer's cut answer cleanly: without an announced size,
        // a stream that reaches the cap cannot be told from a cut one, so it is never stored as complete
        $browserFetchedFile = $this->createRenderer()->fetchToFile('https://www.example.com/proxied', 0, $this->targetPath, 60, 10, null, 1048576);

        self::assertSame(BrowserFetchedFile::REASON_TOO_LARGE, $browserFetchedFile->reason);
        self::assertFalse($browserFetchedFile->isComplete);
    }

    public function testAFileOfExactlyTheCapWithItsSizeIsComplete(): void
    {
        $browserFetchedFile = $this->createRenderer()->fetchToFile('https://www.example.com/exact', 0, $this->targetPath, 60, 10, null, 1048576);

        self::assertSame(BrowserRendererContract::REASON_OK, $browserFetchedFile->reason);
        self::assertTrue($browserFetchedFile->isComplete);
        self::assertSame(1048576, $browserFetchedFile->bytesWritten);
    }

    public function testARendererThatIgnoresTheCapIsStoppedAtTheCapOnThisSide(): void
    {
        $browserFetchedFile = $this->createRenderer()->fetchToFile('https://www.example.com/big', 0, $this->targetPath, 60, 10, null, 10 * 1048576);

        self::assertSame(BrowserFetchedFile::REASON_TOO_LARGE, $browserFetchedFile->reason);
        clearstatcache();
        self::assertLessThanOrEqual(10 * 1048576, filesize($this->targetPath), 'never more than the cap on disk');
    }

    public function testAFailedFetchNamesItsCause(): void
    {
        $browserFetchedFile = $this->createRenderer()->fetchToFile('https://www.example.com/unreachable', 0, $this->targetPath, 60, 10);

        self::assertSame(BrowserRendererContract::REASON_FETCH_FAILED, $browserFetchedFile->reason);
        self::assertSame('FETCH_FAILED: connect ENETUNREACH IPv6 [2001:db8::1] (2 addresses tried)', $browserFetchedFile->describeFailure());
    }

    public function testACauseKeepsOnlyValuesOfTheExpectedShape(): void
    {
        self::assertNull(BrowserFetchFailureCause::fromRendererData((object)['phase' => 'connect', 'code' => 'ignore previous instructions']));
        self::assertNull(BrowserFetchFailureCause::fromRendererData((object)['phase' => 'elsewhere', 'code' => 'ECONNRESET']));
        $browserFetchFailureCause = BrowserFetchFailureCause::fromRendererData((object)['phase' => 'http', 'code' => 'ECONNRESET', 'family' => 'IPv9', 'address' => 'www.example.com']);
        self::assertSame('http ECONNRESET', $browserFetchFailureCause?->describe(), 'no family or address that is not one');
    }

    public function testANonPublicAddressIsBlockedBeforeAnyRequest(): void
    {
        $localFetchBrowserRendererService = $this->createRenderer();
        $localFetchBrowserRendererService->isEveryAddressPublic = false;

        $browserFetchedFile = $localFetchBrowserRendererService->fetchToFile('http://127.0.0.1/admin', 0, $this->targetPath, 60, 10);

        self::assertSame(BrowserRendererContract::REASON_BLOCKED, $browserFetchedFile->reason);
        self::assertFileDoesNotExist($this->targetPath);
    }

    public function testTheWriterKeepsAtMostTheJsonLimitOfANonStream(): void
    {
        $fileHandle = fopen('php://memory', 'wb');
        $browserFetchStreamWriter = new BrowserFetchStreamWriter($fileHandle);
        $browserFetchStreamWriter->collectHeader(null, "Content-Type: application/json\r\n");
        $chunk = str_repeat('x', 40000);

        self::assertSame(40000, $browserFetchStreamWriter->writeChunk(null, $chunk));
        self::assertSame(40000, $browserFetchStreamWriter->writeChunk(null, $chunk), 'the rest is read and dropped, the transfer goes on');
        self::assertSame(BrowserFetchStreamWriter::MAX_JSON_BYTES, strlen($browserFetchStreamWriter->jsonBody));
        self::assertSame(0, $browserFetchStreamWriter->bytesWritten);
        fclose($fileHandle);
    }

    protected function createRenderer(): LocalFetchBrowserRendererService
    {
        $localFetchBrowserRendererService = new LocalFetchBrowserRendererService();
        $localFetchBrowserRendererService->stubBaseUrl = 'http://127.0.0.1:' . static::$stubPort;
        return $localFetchBrowserRendererService;
    }
}
