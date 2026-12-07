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
 * problem; the closing lines name each problem with its own cause ({@see buildFailureLines()}), the contract only when it
 * does not fit. Draining peers and an answer of a draining pod (a rollout) are notes, no problem.
 */
#[AsCommand(
    name: 'app:agent-browser:check-renderer',
    description: 'Checks the browser renderer deployments: /healthz answers, the contract version matches this package (BrowserRendererContract), the sessions deployment serves sessions, the session pods reach their peers (draining peers are a note). Exit 1 on a problem, each named with its own cause',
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
            $symfonyStyle->error($this->buildFailureLines($deploymentChecks));
            return Command::FAILURE;
        }
        $symfonyStyle->success('The browser renderer answers with a matching contract.');
        return Command::SUCCESS;
    }

    /**
     * The closing lines of a failed check: one line per problem, named by its deployment, each with its own cause. A
     * contract line only for a deployment whose answering pod named a contract this package does not work with, with
     * that pod's version and the range this package needs.
     * @param BrowserRendererDeploymentCheck[] $deploymentChecks
     * @return string[]
     */
    public function buildFailureLines(array $deploymentChecks): array
    {
        $failureLines = ['The browser renderer check failed:'];
        foreach ($deploymentChecks as $deploymentCheck) {
            foreach ($deploymentCheck->problems as $problem) {
                $failureLines[] = '- ' . $deploymentCheck->deployment . ': ' . $problem;
            }
        }
        foreach ($deploymentChecks as $deploymentCheck) {
            if ($deploymentCheck->hasContractMismatch()) {
                $failureLines[] = 'The renderer of ' . $deploymentCheck->deployment . ' does not fit this package: it answers contract '
                    . ($deploymentCheck->health?->contractVersion ?? 'unknown') . ', this package (' . BrowserRendererContract::CONTRACT_VERSION
                    . ') needs ' . BrowserRendererContract::MINIMUM_CONTRACT_VERSION . ' or newer within the major.';
            }
        }
        return $failureLines;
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
            'drainingPeers' => $browserRendererDeploymentCheck->health?->drainingPeers,
            'unreachablePeers' => $browserRendererDeploymentCheck->health?->unreachablePeers,
            'contractMismatch' => $browserRendererDeploymentCheck->hasContractMismatch(),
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
            $podLine .= $browserRendererHealth->drainingPeers === null
                ? ', reaches ' . ($browserRendererHealth->peersReachable ?? 0) . ' of ' . $browserRendererHealth->peersSeen . ' peers'
                : ', reaches ' . ($browserRendererHealth->countLivePeersReachable() ?? 0) . ' of ' . $browserRendererHealth->countLivePeersSeen() . ' live peers'
                    . ($browserRendererHealth->hasDrainingPeers() ? ', ' . count($browserRendererHealth->drainingPeers) . ' draining (not counted)' : '');
        }
        return $podLine . ' (through the service a random pod answers; run again to see another)';
    }
}
