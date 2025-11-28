<?php

namespace MauticPlugin\MauticCampaignWatchBundle\Command;

use Doctrine\DBAL\Connection;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\EmailBundle\Model\EmailModel;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'mautic:campaigns:check-orphans',
    description: 'Detect and optionally fix orphan leads in campaigns (leads without triggered events)'
)]
class CheckOrphanLeadsCommand extends Command
{
    private SymfonyStyle $io;
    private string $tablePrefix;

    public function __construct(
        private Connection $connection,
        private CoreParametersHelper $coreParametersHelper,
        private ?EmailModel $emailModel = null
    ) {
        parent::__construct();
        $this->tablePrefix = $coreParametersHelper->get('mautic.db_table_prefix', '');
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'campaign-id',
                'c',
                InputOption::VALUE_OPTIONAL,
                'Check a specific campaign ID. If not provided, checks all campaigns.'
            )
            ->addOption(
                'fix',
                'f',
                InputOption::VALUE_NONE,
                'Automatically fix orphan leads by incrementing rotation to force reprocessing'
            )
            ->addOption(
                'limit',
                'l',
                InputOption::VALUE_OPTIONAL,
                'Limit the number of orphan leads to process',
                1000
            )
            ->addOption(
                'days',
                'd',
                InputOption::VALUE_OPTIONAL,
                'Only check leads added in the last N days',
                30
            )
            ->addOption(
                'alert-email',
                null,
                InputOption::VALUE_OPTIONAL,
                'Send alert email to this address if orphans are found'
            )
            ->addOption(
                'min-orphans',
                null,
                InputOption::VALUE_OPTIONAL,
                'Minimum number of orphans to trigger alert email',
                10
            )
            ->addOption(
                'export',
                'e',
                InputOption::VALUE_OPTIONAL,
                'Export results to CSV file (provide file path)'
            )
            ->addOption(
                'check-reentries',
                null,
                InputOption::VALUE_NONE,
                'Also check for leads that have re-entered campaigns multiple times'
            )
            ->addOption(
                'reentry-threshold',
                null,
                InputOption::VALUE_OPTIONAL,
                'Minimum number of re-entries to flag (used with --check-reentries)',
                3
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new SymfonyStyle($input, $output);

        $campaignId = $input->getOption('campaign-id');
        $fix = $input->getOption('fix');
        $limit = (int) $input->getOption('limit');
        $days = (int) $input->getOption('days');
        $alertEmail = $input->getOption('alert-email');
        $minOrphans = (int) $input->getOption('min-orphans');
        $exportPath = $input->getOption('export');
        $checkReentries = $input->getOption('check-reentries');
        $reentryThreshold = (int) $input->getOption('reentry-threshold');

        $this->io->title('Mautic Campaign Orphan Lead Checker');

        // Check for orphan leads
        $orphans = $this->findOrphanLeads($campaignId, $limit, $days);

        $this->io->section('Orphan Leads Analysis');

        if (empty($orphans)) {
            $this->io->success('No orphan leads found!');
        } else {
            $this->io->warning(sprintf('Found %d orphan leads', count($orphans)));
            $this->displayOrphansTable($orphans, $output);

            // Export to CSV if requested
            if ($exportPath) {
                $this->exportToCsv($orphans, $exportPath, 'orphans');
                $this->io->info(sprintf('Orphans exported to: %s', $exportPath));
            }

            // Fix orphans if requested
            if ($fix) {
                $fixed = $this->fixOrphanLeads($orphans);
                $this->io->success(sprintf('Fixed %d orphan leads (rotation incremented)', $fixed));
            }

            // Send alert email if configured
            if ($alertEmail && count($orphans) >= $minOrphans) {
                $this->sendAlertEmail($alertEmail, $orphans);
                $this->io->info(sprintf('Alert email sent to: %s', $alertEmail));
            }
        }

        // Check for re-entries if requested
        if ($checkReentries) {
            $this->io->section('Re-entry Analysis');
            $reentries = $this->findReentries($campaignId, $reentryThreshold, $days);

            if (empty($reentries)) {
                $this->io->success('No excessive re-entries found!');
            } else {
                $this->io->warning(sprintf('Found %d leads with %d+ re-entries', count($reentries), $reentryThreshold));
                $this->displayReentriesTable($reentries, $output);

                if ($exportPath) {
                    $reentryPath = str_replace('.csv', '_reentries.csv', $exportPath);
                    $this->exportToCsv($reentries, $reentryPath, 'reentries');
                    $this->io->info(sprintf('Re-entries exported to: %s', $reentryPath));
                }
            }
        }

        // Show summary statistics
        $this->showStatistics($campaignId, $days);

        return Command::SUCCESS;
    }

    private function findOrphanLeads(?string $campaignId, int $limit, int $days): array
    {
        $prefix = $this->tablePrefix;
        $dateLimit = (new \DateTime())->modify("-{$days} days")->format('Y-m-d H:i:s');

        $sql = "
            SELECT
                cl.lead_id,
                cl.campaign_id,
                c.name as campaign_name,
                l.email,
                l.firstname,
                l.lastname,
                cl.date_added,
                cl.rotation,
                cl.manually_added,
                cl.manually_removed
            FROM {$prefix}campaign_leads cl
            INNER JOIN {$prefix}campaigns c ON c.id = cl.campaign_id
            INNER JOIN {$prefix}leads l ON l.id = cl.lead_id
            LEFT JOIN {$prefix}campaign_lead_event_log cle
                ON cle.lead_id = cl.lead_id
                AND cle.campaign_id = cl.campaign_id
            WHERE cle.id IS NULL
                AND cl.manually_removed = 0
                AND c.is_published = 1
                AND cl.date_added >= :date_limit
        ";

        $params = ['date_limit' => $dateLimit];

        if ($campaignId) {
            $sql .= " AND cl.campaign_id = :campaign_id";
            $params['campaign_id'] = $campaignId;
        }

        $sql .= " ORDER BY cl.date_added DESC LIMIT {$limit}";

        return $this->connection->executeQuery($sql, $params)->fetchAllAssociative();
    }

    private function findReentries(?string $campaignId, int $threshold, int $days): array
    {
        $prefix = $this->tablePrefix;
        $dateLimit = (new \DateTime())->modify("-{$days} days")->format('Y-m-d H:i:s');

        $sql = "
            SELECT
                cl.lead_id,
                cl.campaign_id,
                c.name as campaign_name,
                l.email,
                l.firstname,
                l.lastname,
                cl.rotation as current_rotation,
                COUNT(DISTINCT cle.id) as total_events,
                MIN(cle.date_triggered) as first_trigger,
                MAX(cle.date_triggered) as last_trigger
            FROM {$prefix}campaign_leads cl
            INNER JOIN {$prefix}campaigns c ON c.id = cl.campaign_id
            INNER JOIN {$prefix}leads l ON l.id = cl.lead_id
            LEFT JOIN {$prefix}campaign_lead_event_log cle
                ON cle.lead_id = cl.lead_id
                AND cle.campaign_id = cl.campaign_id
            WHERE cl.manually_removed = 0
                AND c.is_published = 1
                AND cl.rotation >= :threshold
        ";

        $params = ['threshold' => $threshold];

        if ($campaignId) {
            $sql .= " AND cl.campaign_id = :campaign_id";
            $params['campaign_id'] = $campaignId;
        }

        $sql .= " GROUP BY cl.lead_id, cl.campaign_id, c.name, l.email, l.firstname, l.lastname, cl.rotation";
        $sql .= " HAVING cl.rotation >= :threshold2";
        $params['threshold2'] = $threshold;
        $sql .= " ORDER BY cl.rotation DESC LIMIT 500";

        return $this->connection->executeQuery($sql, $params)->fetchAllAssociative();
    }

    private function fixOrphanLeads(array $orphans): int
    {
        $prefix = $this->tablePrefix;
        $fixed = 0;

        foreach ($orphans as $orphan) {
            $sql = "
                UPDATE {$prefix}campaign_leads
                SET rotation = rotation + 1
                WHERE lead_id = :lead_id
                AND campaign_id = :campaign_id
            ";

            $this->connection->executeStatement($sql, [
                'lead_id' => $orphan['lead_id'],
                'campaign_id' => $orphan['campaign_id'],
            ]);

            $fixed++;
        }

        return $fixed;
    }

    private function displayOrphansTable(array $orphans, OutputInterface $output): void
    {
        $table = new Table($output);
        $table->setHeaders(['Lead ID', 'Email', 'Campaign', 'Date Added', 'Rotation']);

        $displayed = 0;
        foreach ($orphans as $orphan) {
            if ($displayed >= 20) {
                break;
            }
            $table->addRow([
                $orphan['lead_id'],
                $orphan['email'] ?? 'N/A',
                substr($orphan['campaign_name'], 0, 30),
                $orphan['date_added'],
                $orphan['rotation'],
            ]);
            $displayed++;
        }

        $table->render();

        if (count($orphans) > 20) {
            $this->io->note(sprintf('Showing first 20 of %d orphans. Use --export to see all.', count($orphans)));
        }
    }

    private function displayReentriesTable(array $reentries, OutputInterface $output): void
    {
        $table = new Table($output);
        $table->setHeaders(['Lead ID', 'Email', 'Campaign', 'Rotations', 'Total Events', 'First Trigger', 'Last Trigger']);

        $displayed = 0;
        foreach ($reentries as $reentry) {
            if ($displayed >= 20) {
                break;
            }
            $table->addRow([
                $reentry['lead_id'],
                $reentry['email'] ?? 'N/A',
                substr($reentry['campaign_name'], 0, 25),
                $reentry['current_rotation'],
                $reentry['total_events'],
                $reentry['first_trigger'] ?? 'N/A',
                $reentry['last_trigger'] ?? 'N/A',
            ]);
            $displayed++;
        }

        $table->render();

        if (count($reentries) > 20) {
            $this->io->note(sprintf('Showing first 20 of %d re-entries. Use --export to see all.', count($reentries)));
        }
    }

    private function showStatistics(?string $campaignId, int $days): void
    {
        $prefix = $this->tablePrefix;
        $dateLimit = (new \DateTime())->modify("-{$days} days")->format('Y-m-d H:i:s');

        $this->io->section('Campaign Statistics (Last ' . $days . ' days)');

        // Total leads in campaigns
        $sql = "
            SELECT
                c.id,
                c.name,
                COUNT(DISTINCT cl.lead_id) as total_leads,
                SUM(CASE WHEN cle.id IS NULL AND cl.manually_removed = 0 THEN 1 ELSE 0 END) as orphan_count,
                AVG(cl.rotation) as avg_rotation
            FROM {$prefix}campaigns c
            LEFT JOIN {$prefix}campaign_leads cl ON cl.campaign_id = c.id AND cl.date_added >= :date_limit
            LEFT JOIN {$prefix}campaign_lead_event_log cle ON cle.lead_id = cl.lead_id AND cle.campaign_id = cl.campaign_id
            WHERE c.is_published = 1
        ";

        $params = ['date_limit' => $dateLimit];

        if ($campaignId) {
            $sql .= " AND c.id = :campaign_id";
            $params['campaign_id'] = $campaignId;
        }

        $sql .= " GROUP BY c.id, c.name ORDER BY orphan_count DESC LIMIT 10";

        $stats = $this->connection->executeQuery($sql, $params)->fetchAllAssociative();

        $table = new Table($this->io);
        $table->setHeaders(['Campaign ID', 'Campaign Name', 'Total Leads', 'Orphans', 'Avg Rotation']);

        foreach ($stats as $stat) {
            $table->addRow([
                $stat['id'],
                substr($stat['name'], 0, 35),
                $stat['total_leads'] ?? 0,
                $stat['orphan_count'] ?? 0,
                round($stat['avg_rotation'] ?? 0, 2),
            ]);
        }

        $table->render();
    }

    private function exportToCsv(array $data, string $path, string $type): void
    {
        $file = fopen($path, 'w');

        if ($type === 'orphans') {
            fputcsv($file, ['lead_id', 'email', 'firstname', 'lastname', 'campaign_id', 'campaign_name', 'date_added', 'rotation']);
            foreach ($data as $row) {
                fputcsv($file, [
                    $row['lead_id'],
                    $row['email'] ?? '',
                    $row['firstname'] ?? '',
                    $row['lastname'] ?? '',
                    $row['campaign_id'],
                    $row['campaign_name'],
                    $row['date_added'],
                    $row['rotation'],
                ]);
            }
        } else {
            fputcsv($file, ['lead_id', 'email', 'firstname', 'lastname', 'campaign_id', 'campaign_name', 'rotations', 'total_events', 'first_trigger', 'last_trigger']);
            foreach ($data as $row) {
                fputcsv($file, [
                    $row['lead_id'],
                    $row['email'] ?? '',
                    $row['firstname'] ?? '',
                    $row['lastname'] ?? '',
                    $row['campaign_id'],
                    $row['campaign_name'],
                    $row['current_rotation'],
                    $row['total_events'],
                    $row['first_trigger'] ?? '',
                    $row['last_trigger'] ?? '',
                ]);
            }
        }

        fclose($file);
    }

    private function sendAlertEmail(string $to, array $orphans): void
    {
        $subject = sprintf('[Mautic Alert] %d Orphan Leads Detected', count($orphans));

        $body = "Orphan leads detected in campaigns:\n\n";
        $body .= sprintf("Total orphans: %d\n\n", count($orphans));

        // Group by campaign
        $byCampaign = [];
        foreach ($orphans as $orphan) {
            $campaignName = $orphan['campaign_name'];
            if (!isset($byCampaign[$campaignName])) {
                $byCampaign[$campaignName] = 0;
            }
            $byCampaign[$campaignName]++;
        }

        $body .= "By Campaign:\n";
        foreach ($byCampaign as $campaign => $count) {
            $body .= sprintf("  - %s: %d orphans\n", $campaign, $count);
        }

        $body .= "\nRun the following command to fix:\n";
        $body .= "php bin/console mautic:campaigns:check-orphans --fix\n";

        // Use PHP mail as fallback
        @mail($to, $subject, $body, "From: mautic@" . gethostname());
    }
}
