<?php

declare(strict_types=1);

namespace DDD\Tests\Browser\Config;

use DDD\Domain\AI\Services\Skills\AISkillFilesLintService;
use DDD\Domain\AI\Services\Skills\AISkillSourcesService;
use DDD\Infrastructure\Libs\Config;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** The module's agent skill files pass the ddd-agents skill-file lint (frontmatter parses, known keys, list shapes) */
class BrowserSkillFilesLintTest extends TestCase
{
    public function testTheSkillFilesPassTheLint(): void
    {
        $skillRootDirectory = dirname(__DIR__, 2) . '/config/app/AI/Skills';
        // a sub-skill named in a frontmatter is resolved through the config roots, as in a host
        Config::addConfigDirectory(dirname(__DIR__, 2) . '/config/app', true);
        // the root of a sub-skill may be a skill of ddd-agents (Agent.Web.Search)
        $agentsPackageDirectory = dirname((string)(new ReflectionClass(AISkillFilesLintService::class))->getFileName(), 6);
        Config::addConfigDirectory($agentsPackageDirectory . '/config/app', true);
        $skillNames = (new AISkillSourcesService())->findDottedNamesInFolder($skillRootDirectory);
        sort($skillNames);
        self::assertSame(['Agent.Web.Browser', 'Agent.Web.BrowserDesign', 'Agent.Web.Downloads', 'Agent.Web.Pages'], $skillNames, 'the lint sees the four skills');
        $skillFileProblems = (new AISkillFilesLintService())->findSkillFileProblems([$skillRootDirectory]);
        self::assertSame([], $skillFileProblems);
    }
}
