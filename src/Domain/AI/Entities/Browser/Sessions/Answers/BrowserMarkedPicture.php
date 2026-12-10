<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Entities\Browser\Sessions\Answers;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The picture of `markPictures`: listed pictures as a sheet of their files, as crops of their cards or as their page
 * area, each marked with its id; what was not marked with the reason. The pixels come from the page (third-party).
 */
class BrowserMarkedPicture extends ValueObject
{
    /** @var string|null `sheet`, `crop` or `page` */
    public ?string $mode = null;

    /** @var string|null The picture, base64 (JPEG); null when none was made (`skipped`) */
    public ?string $content = null;

    public ?string $format = null;

    public ?int $width = null;

    public ?int $height = null;

    /** @var string[] Ids marked in the picture */
    public array $markedIds = [];

    /** @var array<string, string> Ids not marked → why (`offScreen`, `noRoom`, `covered`) */
    public array $notMarkedReasons = [];

    /** @var string[] Ids the list does not know */
    public array $unknownIds = [];

    /** @var string|null Why no picture was made (`covered`: a layer covers the page) */
    public ?string $skipped = null;

    /** @var int|null Tiles without a picture (a sheet or crop) */
    public ?int $missingTiles = null;

    /** @var int|null Viewports a page picture took */
    public ?int $viewports = null;

    /** @var int|null Milliseconds the viewports waited for their pictures */
    public ?int $waitedMs = null;

    /** @var int|null Viewports whose pictures did not stand within the wait */
    public ?int $timedOutViewports = null;
}
