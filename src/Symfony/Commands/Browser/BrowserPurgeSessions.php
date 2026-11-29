<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\Browser;

use DDD\Domain\AI\Services\Browser\BrowserSessionsService;
use DDD\Domain\AI\Services\Browser\Downloads\BrowserDownloadsService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Deletes browser sessions and their log after `AI.Browser.sessions.retentionDays` (a daily cron; 500 per run). The
 * same run marks running download jobs without progress as STALLED (resumable) and deletes the rows of download jobs
 * that ended before the retention time; their files stay in the drive.
 */
#[AsCommand(name: 'app:agent-browser:purge-sessions',
    aliases: ['app:browser:purge-sessions'], description: 'Deletes browser sessions and their log older than AI.Browser.sessions.retentionDays (500 per run; --dryRun counts), marks stalled download jobs, deletes the rows of ended ones (files stay)')]
class BrowserPurgeSessions extends Command
{
    protected function configure(): void
    {
        $this->addOption('dryRun', null, InputOption::VALUE_NONE, 'Count, delete nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var BrowserSessionsService $browserSessionsService */
        $browserSessionsService = DDDService::instance()->getService(BrowserSessionsService::class);
        $isDryRun = (bool)$input->getOption('dryRun');
        $sessionCount = $browserSessionsService->purgeExpiredSessions($isDryRun);
        $symfonyStyle = new SymfonyStyle($input, $output);
        $symfonyStyle->success(($isDryRun ? 'would delete ' : 'deleted ') . $sessionCount . ' browser session(s) with their log');
        /** @var BrowserDownloadsService $browserDownloadsService */
        $browserDownloadsService = DDDService::instance()->getService(BrowserDownloadsService::class);
        if (!$isDryRun) {
            $symfonyStyle->success('marked ' . $browserDownloadsService->markStalledJobs() . ' download job(s) without progress as stalled');
        }
        $retentionDays = (int)(Config::get('AI.Browser.sessions.retentionDays') ?? 0);
        if ($retentionDays > 0) {
            $jobCount = $browserDownloadsService->purgeJobsEndedBefore((new DateTime())->modify('-' . $retentionDays . ' days'), $isDryRun);
            $symfonyStyle->success(($isDryRun ? 'would delete ' : 'deleted ') . 'the rows of ' . $jobCount . ' ended download job(s); their files stay in the drive');
        }
        return Command::SUCCESS;
    }
}
