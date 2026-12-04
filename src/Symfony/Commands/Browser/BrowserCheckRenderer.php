<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\Browser;

use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererContract;
use DDD\Domain\AI\Entities\Browser\Renderer\BrowserRendererDeploymentCheck;
use DDD\Domain\AI\Services\Browser\BrowserRendererService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The deploy check of the browser renderer: each configured deployment answers `/healthz` with a contract version this
 * package works with, and the sessions deployment runs in role `session` or `all`. An application's own page screenshot
 * call is listed as row `pageScreenshots` (not probed; a problem only when it says it is not available). Exit 1 on any
 * problem.
 */
#[AsCommand(
    name: 'app:agent-browser:check-renderer',
    description: 'Checks the browser renderer deployments: /healthz answers, the contract version matches this package (BrowserRendererContract), the sessions deployment serves sessions. Exit 1 on a problem',
    aliases: ['app:browser:check-renderer']
)]
class BrowserCheckRenderer extends Command
{
    protected function configure(): void
    {
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'table or json', 'table');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var BrowserRendererService $browserRendererService */
        $browserRendererService = DDDService::instance()->getService(BrowserRendererService::class);
        $browserRendererDeploymentChecks = $browserRendererService->checkDeployments();
        $deploymentChecks = array_values($browserRendererDeploymentChecks->getElements());
        $isHealthy = $browserRendererDeploymentChecks->areAllHealthy();
        if ($input->getOption('format') === 'json') {
            $output->writeln((string)json_encode([
                'packageContractVersion' => BrowserRendererContract::CONTRACT_VERSION,
                'minimumContractVersion' => BrowserRendererContract::MINIMUM_CONTRACT_VERSION,
                'healthy' => $isHealthy,
                'deployments' => array_map([$this, 'buildDeploymentCheckRow'], $deploymentChecks),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return $isHealthy ? Command::SUCCESS : Command::FAILURE;
        }
        $symfonyStyle = new SymfonyStyle($input, $output);
        if ($deploymentChecks === []) {
            $symfonyStyle->error('No browser renderer is configured (AI.Browser.renderer: endpoint / endpointEnv).');
            return Command::FAILURE;
        }
        $tableRows = [];
        foreach ($deploymentChecks as $deploymentCheck) {
            $tableRows[] = [
                $deploymentCheck->deployment,
                $deploymentCheck->baseUrl,
                $deploymentCheck->health?->status ?? '—',
                $deploymentCheck->health?->role ?? '—',
                $deploymentCheck->health?->contractVersion ?? '—',
                $deploymentCheck->health?->chromeVersion ?? '—',
                ($deploymentCheck->problems === [] ? 'OK' : implode('; ', $deploymentCheck->problems)) . ($deploymentCheck->note !== null ? ' (' . $deploymentCheck->note . ')' : ''),
            ];
        }
        $symfonyStyle->table(['Deployment', 'Base URL', 'Status', 'Role', 'Contract', 'Chrome', 'Check'], $tableRows);
        foreach ($deploymentChecks as $deploymentCheck) {
            $podLine = $this->buildPodLine($deploymentCheck);
            if ($podLine !== null) {
                $symfonyStyle->text($podLine);
            }
        }
        if (!$isHealthy) {
            $symfonyStyle->error('The browser renderer does not fit this package (contract ' . BrowserRendererContract::CONTRACT_VERSION . ', at least ' . BrowserRendererContract::MINIMUM_CONTRACT_VERSION . ').');
            return Command::FAILURE;
        }
        $symfonyStyle->success('The browser renderer answers with a matching contract.');
        return Command::SUCCESS;
    }

    /** The JSON row of a check (the command's output format) */
    public function buildDeploymentCheckRow(BrowserRendererDeploymentCheck $browserRendererDeploymentCheck): object
    {
        return (object)[
            'deployment' => $browserRendererDeploymentCheck->deployment,
            'baseUrl' => $browserRendererDeploymentCheck->baseUrl,
            'status' => $browserRendererDeploymentCheck->health?->status,
            'role' => $browserRendererDeploymentCheck->health?->role,
            'contractVersion' => $browserRendererDeploymentCheck->health?->contractVersion,
            'chromeVersion' => $browserRendererDeploymentCheck->health?->chromeVersion,
            'httpStatusCode' => $browserRendererDeploymentCheck->health?->httpStatusCode,
            'podIncarnation' => $browserRendererDeploymentCheck->health?->podIncarnation,
            'draining' => $browserRendererDeploymentCheck->health?->isDraining,
            'peersSeen' => $browserRendererDeploymentCheck->health?->peersSeen,
            'peersReachable' => $browserRendererDeploymentCheck->health?->peersReachable,
            'problems' => $browserRendererDeploymentCheck->problems,
            'note' => $browserRendererDeploymentCheck->note,
        ];
    }

    /**
     * The line about the pod that answered (a renderer that names its pod): its incarnation, whether it drains, how many
     * peers it reaches. Through a service a random pod answers, so a second run may show another one. Null without pod
     * fields.
     */
    public function buildPodLine(BrowserRendererDeploymentCheck $browserRendererDeploymentCheck): ?string
    {
        $browserRendererHealth = $browserRendererDeploymentCheck->health;
        if ($browserRendererHealth?->podIncarnation === null) {
            return null;
        }
        $podLine = $browserRendererDeploymentCheck->deployment . ': answered by pod ' . $browserRendererHealth->podIncarnation
            . ($browserRendererHealth->isDraining === true ? ' (draining)' : '');
        if ($browserRendererHealth->peersSeen !== null) {
            $podLine .= ', reaches ' . ($browserRendererHealth->peersReachable ?? 0) . ' of ' . $browserRendererHealth->peersSeen . ' peers';
        }
        return $podLine . ' (through the service a random pod answers; run again to see another)';
    }
}
