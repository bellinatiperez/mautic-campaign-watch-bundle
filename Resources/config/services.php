<?php

declare(strict_types=1);

use MauticPlugin\MauticCampaignWatchBundle\Command\CheckOrphanLeadsCommand;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $configurator): void {
    $services = $configurator->services()
        ->defaults()
        ->autowire()
        ->autoconfigure();

    $services->load('MauticPlugin\\MauticCampaignWatchBundle\\', dirname(__DIR__, 2))
        ->exclude([
            dirname(__DIR__, 2).'/Config/',
            dirname(__DIR__, 2).'/Tests/',
        ]);

    $services->set(CheckOrphanLeadsCommand::class)
        ->tag('console.command');
};
