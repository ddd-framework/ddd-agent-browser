<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFileContent;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Tests\Browser\Fakes\Downloads\InteractiveBrowserAgentSessionsService;

/** Browser sessions whose drive is a map of references to bytes (no drive store) */
class DriveFilesBrowserAgentSessionsService extends InteractiveBrowserAgentSessionsService
{
    /** @var AgentDriveFileContent[] Files by the argument that names them */
    public array $driveFilesByArgument = [];

    public function __construct(public UploadsBrowserRendererService $uploadsBrowserRendererService = new UploadsBrowserRendererService())
    {
        parent::__construct($uploadsBrowserRendererService);
    }

    protected function readDriveFileForUpload(AgentToolCallProvenance $callProvenance, string $fileArgument): AgentDriveFileContent
    {
        return $this->driveFilesByArgument[$fileArgument] ?? throw new BadRequestException($fileArgument . ' is not in the drive');
    }
}
