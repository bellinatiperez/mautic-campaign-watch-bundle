<?php

declare(strict_types=1);

namespace MauticPlugin\MauticCampaignWatchBundle\Controller;

use Doctrine\DBAL\Connection;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Service\FlashBag;
use Mautic\CoreBundle\Translation\Translator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * Controller for Campaign Watch - monitoring orphan leads in campaigns
 */
class CampaignWatchController
{
    private string $tablePrefix;

    public function __construct(
        private Connection $connection,
        private CoreParametersHelper $coreParametersHelper,
        private Translator $translator,
        private FlashBag $flashBag,
        private Environment $twig,
        private UrlGeneratorInterface $urlGenerator
    ) {
        $this->tablePrefix = (string) ($coreParametersHelper->get('mautic.db_table_prefix') ?? '');
    }

    /**
     * Main dashboard with statistics and orphan list
     */
    public function indexAction(Request $request, int $page = 1): Response
    {
        $limit = 30;
        $offset = ($page - 1) * $limit;
        $days = (int) $request->query->get('days', 30);
        $campaignId = $request->query->get('campaign_id');

        // Get statistics
        $statistics = $this->getStatistics($days, $campaignId);

        // Get orphan leads
        $orphans = $this->findOrphanLeads($campaignId, $limit, $offset, $days);
        $totalOrphans = $this->countOrphanLeads($campaignId, $days);
        $totalPages = (int) ceil($totalOrphans / $limit);

        // Get campaigns for filter
        $campaigns = $this->getPublishedCampaigns();

        // Get re-entries summary
        $reentriesSummary = $this->getReentriesSummary($days, $campaignId);

        $content = $this->twig->render('@MauticCampaignWatch/CampaignWatch/index.html.twig', [
            'statistics' => $statistics,
            'orphans' => $orphans,
            'reentriesSummary' => $reentriesSummary,
            'campaigns' => $campaigns,
            'selectedCampaign' => $campaignId,
            'days' => $days,
            'page' => $page,
            'totalPages' => $totalPages,
            'totalOrphans' => $totalOrphans,
            'activeLink' => '#mautic_campaignwatch_index',
            'mauticContent' => 'campaignWatch',
        ]);

        if ($request->isXmlHttpRequest()) {
            return new JsonResponse([
                'newContent' => $content,
                'route' => $this->urlGenerator->generate('mautic_campaignwatch_index', ['page' => $page]),
                'mauticContent' => 'campaignWatch',
            ]);
        }

        return new Response($content);
    }

    /**
     * Fix orphan leads for a specific campaign or all
     */
    public function fixAction(Request $request): Response
    {
        $campaignId = $request->query->get('campaign_id');
        $leadId = $request->query->get('lead_id');
        $days = (int) $request->query->get('days', 30);

        $fixed = 0;

        if ($leadId && $campaignId) {
            // Fix single lead
            $fixed = $this->fixSingleOrphan((int) $leadId, (int) $campaignId);
            $message = $this->translator->trans('mautic.campaignwatch.lead.fixed', ['%count%' => $fixed]);
        } else {
            // Fix all orphans (optionally filtered by campaign)
            $orphans = $this->findOrphanLeads($campaignId, 10000, 0, $days);
            $fixed = $this->fixOrphanLeads($orphans);
            $message = $this->translator->trans('mautic.campaignwatch.orphans.fixed', ['%count%' => $fixed]);
        }

        if ($request->isXmlHttpRequest()) {
            return new JsonResponse([
                'success' => true,
                'fixed' => $fixed,
                'message' => $message,
            ]);
        }

        $this->flashBag->add($message, FlashBag::LEVEL_SUCCESS);

        return new Response('', Response::HTTP_FOUND, [
            'Location' => $this->urlGenerator->generate('mautic_campaignwatch_index'),
        ]);
    }

    /**
     * View details of orphans for a specific campaign
     */
    public function campaignAction(Request $request, int $id): Response
    {
        $days = (int) $request->query->get('days', 30);
        $page = (int) $request->query->get('page', 1);
        $limit = 50;
        $offset = ($page - 1) * $limit;

        // Get campaign info
        $campaign = $this->getCampaign($id);

        if (!$campaign) {
            $this->flashBag->add('Campaign not found', FlashBag::LEVEL_ERROR);
            return new Response('', Response::HTTP_FOUND, [
                'Location' => $this->urlGenerator->generate('mautic_campaignwatch_index'),
            ]);
        }

        // Get orphans for this campaign
        $orphans = $this->findOrphanLeads((string) $id, $limit, $offset, $days);
        $totalOrphans = $this->countOrphanLeads((string) $id, $days);
        $totalPages = (int) ceil($totalOrphans / $limit);

        // Get re-entries for this campaign
        $reentries = $this->findReentries((string) $id, 3, $days, 100);

        // Get campaign statistics
        $stats = $this->getCampaignStats($id, $days);

        $content = $this->twig->render('@MauticCampaignWatch/CampaignWatch/campaign.html.twig', [
            'campaign' => $campaign,
            'orphans' => $orphans,
            'reentries' => $reentries,
            'stats' => $stats,
            'days' => $days,
            'page' => $page,
            'totalPages' => $totalPages,
            'totalOrphans' => $totalOrphans,
            'activeLink' => '#mautic_campaignwatch_index',
            'mauticContent' => 'campaignWatch',
        ]);

        if ($request->isXmlHttpRequest()) {
            return new JsonResponse([
                'newContent' => $content,
                'route' => $this->urlGenerator->generate('mautic_campaignwatch_campaign', ['id' => $id]),
                'mauticContent' => 'campaignWatch',
            ]);
        }

        return new Response($content);
    }

    /**
     * Export orphans to CSV
     */
    public function exportAction(Request $request): Response
    {
        $campaignId = $request->query->get('campaign_id');
        $days = (int) $request->query->get('days', 30);
        $type = $request->query->get('type', 'orphans');

        $response = new StreamedResponse(function () use ($campaignId, $days, $type) {
            $handle = fopen('php://output', 'w');

            if ($type === 'orphans') {
                fputcsv($handle, ['Lead ID', 'Email', 'First Name', 'Last Name', 'Campaign ID', 'Campaign Name', 'Date Added', 'Rotation']);
                $data = $this->findOrphanLeads($campaignId, 100000, 0, $days);
                foreach ($data as $row) {
                    fputcsv($handle, [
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
                fputcsv($handle, ['Lead ID', 'Email', 'First Name', 'Last Name', 'Campaign ID', 'Campaign Name', 'Rotations', 'Total Events', 'First Trigger', 'Last Trigger']);
                $data = $this->findReentries($campaignId, 3, $days, 100000);
                foreach ($data as $row) {
                    fputcsv($handle, [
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

            fclose($handle);
        });

        $filename = sprintf('campaign_watch_%s_%s.csv', $type, date('Y-m-d'));
        $response->headers->set('Content-Type', 'text/csv');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');

        return $response;
    }

    /**
     * Remove lead from campaign
     */
    public function removeLeadAction(Request $request): Response
    {
        $leadId = (int) $request->query->get('lead_id');
        $campaignId = (int) $request->query->get('campaign_id');

        if (!$leadId || !$campaignId) {
            return new JsonResponse(['success' => false, 'message' => 'Missing parameters'], 400);
        }

        $prefix = $this->tablePrefix;
        $sql = "UPDATE {$prefix}campaign_leads SET manually_removed = 1 WHERE lead_id = :lead_id AND campaign_id = :campaign_id";
        $this->connection->executeStatement($sql, ['lead_id' => $leadId, 'campaign_id' => $campaignId]);

        if ($request->isXmlHttpRequest()) {
            return new JsonResponse([
                'success' => true,
                'message' => $this->translator->trans('mautic.campaignwatch.lead.removed'),
            ]);
        }

        $this->flashBag->add('mautic.campaignwatch.lead.removed', FlashBag::LEVEL_SUCCESS);

        return new Response('', Response::HTTP_FOUND, [
            'Location' => $this->urlGenerator->generate('mautic_campaignwatch_index'),
        ]);
    }

    // ========== Private Helper Methods ==========

    private function getStatistics(int $days, ?string $campaignId): array
    {
        $prefix = $this->tablePrefix;
        $dateLimit = (new \DateTime())->modify("-{$days} days")->format('Y-m-d H:i:s');

        $sql = "
            SELECT
                COUNT(DISTINCT cl.lead_id) as total_leads,
                SUM(CASE WHEN cle.id IS NULL AND cl.manually_removed = 0 THEN 1 ELSE 0 END) as orphan_count,
                COUNT(DISTINCT c.id) as campaign_count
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

        return $this->connection->executeQuery($sql, $params)->fetchAssociative() ?: [
            'total_leads' => 0,
            'orphan_count' => 0,
            'campaign_count' => 0,
        ];
    }

    private function findOrphanLeads(?string $campaignId, int $limit, int $offset, int $days): array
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
                cl.rotation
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

        $sql .= " ORDER BY cl.date_added DESC LIMIT {$limit} OFFSET {$offset}";

        return $this->connection->executeQuery($sql, $params)->fetchAllAssociative();
    }

    private function countOrphanLeads(?string $campaignId, int $days): int
    {
        $prefix = $this->tablePrefix;
        $dateLimit = (new \DateTime())->modify("-{$days} days")->format('Y-m-d H:i:s');

        $sql = "
            SELECT COUNT(*) as total
            FROM {$prefix}campaign_leads cl
            INNER JOIN {$prefix}campaigns c ON c.id = cl.campaign_id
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

        $result = $this->connection->executeQuery($sql, $params)->fetchAssociative();

        return (int) ($result['total'] ?? 0);
    }

    private function findReentries(?string $campaignId, int $threshold, int $days, int $limit = 500): array
    {
        $prefix = $this->tablePrefix;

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
        $sql .= " ORDER BY cl.rotation DESC LIMIT {$limit}";

        return $this->connection->executeQuery($sql, $params)->fetchAllAssociative();
    }

    private function getReentriesSummary(int $days, ?string $campaignId): array
    {
        $reentries = $this->findReentries($campaignId, 3, $days, 1000);

        return [
            'total' => count($reentries),
            'high' => count(array_filter($reentries, fn($r) => $r['current_rotation'] >= 10)),
            'medium' => count(array_filter($reentries, fn($r) => $r['current_rotation'] >= 5 && $r['current_rotation'] < 10)),
        ];
    }

    private function fixOrphanLeads(array $orphans): int
    {
        $prefix = $this->tablePrefix;
        $fixed = 0;

        foreach ($orphans as $orphan) {
            $sql = "UPDATE {$prefix}campaign_leads SET rotation = rotation + 1 WHERE lead_id = :lead_id AND campaign_id = :campaign_id";
            $this->connection->executeStatement($sql, [
                'lead_id' => $orphan['lead_id'],
                'campaign_id' => $orphan['campaign_id'],
            ]);
            $fixed++;
        }

        return $fixed;
    }

    private function fixSingleOrphan(int $leadId, int $campaignId): int
    {
        $prefix = $this->tablePrefix;
        $sql = "UPDATE {$prefix}campaign_leads SET rotation = rotation + 1 WHERE lead_id = :lead_id AND campaign_id = :campaign_id";

        return $this->connection->executeStatement($sql, [
            'lead_id' => $leadId,
            'campaign_id' => $campaignId,
        ]);
    }

    private function getPublishedCampaigns(): array
    {
        $prefix = $this->tablePrefix;
        $sql = "SELECT id, name FROM {$prefix}campaigns WHERE is_published = 1 ORDER BY name ASC";

        return $this->connection->executeQuery($sql)->fetchAllAssociative();
    }

    private function getCampaign(int $id): ?array
    {
        $prefix = $this->tablePrefix;
        $sql = "SELECT id, name, is_published, date_added, date_modified FROM {$prefix}campaigns WHERE id = :id";

        return $this->connection->executeQuery($sql, ['id' => $id])->fetchAssociative() ?: null;
    }

    private function getCampaignStats(int $campaignId, int $days): array
    {
        $prefix = $this->tablePrefix;
        $dateLimit = (new \DateTime())->modify("-{$days} days")->format('Y-m-d H:i:s');

        $sql = "
            SELECT
                COUNT(DISTINCT cl.lead_id) as total_leads,
                SUM(CASE WHEN cle.id IS NULL AND cl.manually_removed = 0 THEN 1 ELSE 0 END) as orphan_count,
                AVG(cl.rotation) as avg_rotation,
                MAX(cl.rotation) as max_rotation,
                COUNT(DISTINCT cle.id) as total_events
            FROM {$prefix}campaign_leads cl
            LEFT JOIN {$prefix}campaign_lead_event_log cle ON cle.lead_id = cl.lead_id AND cle.campaign_id = cl.campaign_id
            WHERE cl.campaign_id = :campaign_id
                AND cl.date_added >= :date_limit
        ";

        return $this->connection->executeQuery($sql, [
            'campaign_id' => $campaignId,
            'date_limit' => $dateLimit,
        ])->fetchAssociative() ?: [];
    }
}
