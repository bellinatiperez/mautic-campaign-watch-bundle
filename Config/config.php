<?php

return [
    'name'        => 'Campaign Watch',
    'description' => 'Monitor and fix orphan leads in campaigns',
    'version'     => '1.1.0',
    'author'      => 'Custom',

    'routes' => [
        'main' => [
            'mautic_campaignwatch_index' => [
                'path' => '/campaignwatch/{page}',
                'controller' => 'MauticPlugin\MauticCampaignWatchBundle\Controller\CampaignWatchController::indexAction',
                'defaults' => ['page' => 1],
            ],
            'mautic_campaignwatch_campaign' => [
                'path' => '/campaignwatch/campaign/{id}',
                'controller' => 'MauticPlugin\MauticCampaignWatchBundle\Controller\CampaignWatchController::campaignAction',
                'requirements' => ['id' => '\d+'],
            ],
            'mautic_campaignwatch_fix' => [
                'path' => '/campaignwatch/fix',
                'controller' => 'MauticPlugin\MauticCampaignWatchBundle\Controller\CampaignWatchController::fixAction',
            ],
            'mautic_campaignwatch_remove' => [
                'path' => '/campaignwatch/remove',
                'controller' => 'MauticPlugin\MauticCampaignWatchBundle\Controller\CampaignWatchController::removeLeadAction',
            ],
            'mautic_campaignwatch_export' => [
                'path' => '/campaignwatch/export',
                'controller' => 'MauticPlugin\MauticCampaignWatchBundle\Controller\CampaignWatchController::exportAction',
            ],
        ],
    ],

    'menu' => [
        'main' => [
            'items' => [
                'mautic.campaignwatch.menu.index' => [
                    'route' => 'mautic_campaignwatch_index',
                    'parent' => 'mautic.core.channels',
                    'priority' => 50,
                ],
            ],
        ],
    ],

    'services' => [
        'commands' => [
            'mautic.campaign_watch.command.check_orphans' => [
                'class'     => \MauticPlugin\MauticCampaignWatchBundle\Command\CheckOrphanLeadsCommand::class,
                'arguments' => [
                    'doctrine.dbal.default_connection',
                    'mautic.helper.core_parameters',
                ],
                'tag' => 'console.command',
            ],
        ],
        'controllers' => [
            'mautic.campaignwatch.controller' => [
                'class' => \MauticPlugin\MauticCampaignWatchBundle\Controller\CampaignWatchController::class,
                'arguments' => [
                    'doctrine.dbal.default_connection',
                    'mautic.helper.core_parameters',
                    'translator',
                    'mautic.core.service.flashbag',
                    'twig',
                    'router',
                ],
                'public' => true,
                'tags' => [
                    'controller.service_arguments',
                ],
            ],
        ],
    ],
];
