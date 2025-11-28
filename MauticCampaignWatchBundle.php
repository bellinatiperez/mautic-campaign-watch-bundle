<?php

declare(strict_types=1);

namespace MauticPlugin\MauticCampaignWatchBundle;

use Mautic\PluginBundle\Bundle\PluginBundleBase;

/**
 * MauticCampaignWatchBundle - Monitor and fix orphan leads in campaigns.
 *
 * This plugin identifies leads that were added to campaigns but never
 * had any events triggered, allowing administrators to fix or remove them.
 */
class MauticCampaignWatchBundle extends PluginBundleBase
{
    /**
     * {@inheritdoc}
     */
    public function getPath(): string
    {
        return __DIR__;
    }
}
