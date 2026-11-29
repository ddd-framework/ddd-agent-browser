<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Domain\Browser\Downloads;

use DDD\Domain\AI\Entities\Browser\Files\BrowserFetchedFile;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFetchStreamWriter;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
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

        $browserFetchedFile = $this->createRenderer()->fetchToFile('https://www.example.com/big', 0, $this->targetPath, 60, 10);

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

        $browserFetchedFile = $this->createRenderer()->fetchToFile('https://www.example.com/big', 60 * 1048576, $this->targetPath, 60, 10);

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
