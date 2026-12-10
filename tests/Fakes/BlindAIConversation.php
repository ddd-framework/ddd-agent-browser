<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Fakes;

use DDD\Domain\AI\Entities\Conversations\AIConversation;
use ReflectionClass;

/** A conversation whose model sees no images */
class BlindAIConversation extends AIConversation
{
    public static function build(): static
    {
        /** @var static $blindAIConversation */
        $blindAIConversation = (new ReflectionClass(static::class))->newInstanceWithoutConstructor();
        return $blindAIConversation;
    }

    public function findEffectiveModelHasVision(): bool
    {
        return false;
    }
}
