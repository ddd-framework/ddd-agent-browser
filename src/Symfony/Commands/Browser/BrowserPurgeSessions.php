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
 * same run deletes the rows of download jobs that ended before the retention time; their files stay in the drive. A
 * download with a running background job is marked STALLED by the check of that job (ddd-agents); a RUNNING download
 * without progress whose worker chain is gone (no background job, e.g. started before the move) is marked STALLED here
 * ({@see BrowserDownloadsService::markStalledJobsWithoutWorker()}; with a conversation it is reported once).
 */
#[AsCommand(name: 'app:agent-browser:purge-sessions',
    aliases: ['app:browser:purge-sessions'], description: 'Deletes browser sessions and their log older than AI.Browser.sessions.retentionDays (500 per run; --dryRun counts) and the rows of ended download jobs (files stay)')]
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
            $stalledCount = $browserDownloadsService->markStalledJobsWithoutWorker();
            $symfonyStyle->success('marked ' . $stalledCount . ' download job(s) without progress and without a worker STALLED');
        }
        $retentionDays = (int)(Config::get('AI.Browser.sessions.retentionDays') ?? 0);
        if ($retentionDays > 0) {
            $jobCount = $browserDownloadsService->purgeJobsEndedBefore((new DateTime())->modify('-' . $retentionDays . ' days'), $isDryRun);
            $symfonyStyle->success(($isDryRun ? 'would delete ' : 'deleted ') . 'the rows of ' . $jobCount . ' ended download job(s); their files stay in the drive');
        }
        return Command::SUCCESS;
    }
}
