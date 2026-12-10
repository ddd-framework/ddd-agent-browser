<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Config;

use PHPUnit\Framework\TestCase;

/**
 * The rules of the skill Agent.Web.Downloads that keep picture names and saved formats honest: a name from hover text
 * or only a file name stays unsure unless the list shows it (`alt confirms`), a sheet confirms no name, the delivered
 * format is kept.
 */
class BrowserDownloadsSkillTextTest extends TestCase
{
    public function testThePictureNameAndFormatRulesStandInTheSkill(): void
    {
        $skillText = (string)file_get_contents(dirname(__DIR__, 2) . '/config/app/AI/Skills/Agent/Web/Downloads.md');
        $skillText = (string)preg_replace('/\s+/', ' ', $skillText);

        foreach ([
            'a `?` line you did not check stays unsure',
            '`file name:` a name taken only from the file\'s name',
            'sure only when the list shows the same name as visible text or alt of that picture',
            'says the name comes from hover text or from a file name',
            'A sheet shows what a picture is, never whose name it carries',
            'when it ends in `alt confirms`, the alt names the same person: the pairing counts as sure',
            'that the name is confirmed by the alt text',
            'saved as WebP (.webp; the address says .jpg)',
            'Keep the delivered format unless the owner explicitly asked for a format',
            'in one step in the shell, never by fetching them again',
        ] as $rule) {
            self::assertStringContainsString($rule, $skillText);
        }
    }
}
