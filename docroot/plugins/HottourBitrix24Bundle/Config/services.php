<?php

declare(strict_types=1);

use Mautic\CoreBundle\DependencyInjection\MauticCoreExtension;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return function (ContainerConfigurator $configurator): void {
    $services = $configurator->services()
        ->defaults()
        ->autowire()
        ->autoconfigure()
        ->public();

    $services->load('MauticPlugin\\HottourBitrix24Bundle\\', '../')
        ->exclude('../{'.implode(',', array_merge(MauticCoreExtension::DEFAULT_EXCLUDES, ['Translations', 'Command/FileSource.php', 'Service/Bitrix24Client.php', 'Service/SamoClient.php'])).'}');

    // контроллер моста: аргументы действий (Request) подставляет Symfony
    $services->set(MauticPlugin\HottourBitrix24Bundle\Controller\BridgeController::class)->tag('controller.service_arguments');
    $services->set(MauticPlugin\HottourBitrix24Bundle\Controller\DeliveryController::class)->tag('controller.service_arguments');

    // IntegrationHelper ищет интеграцию по имени сервиса mautic.integration.<имя>
    $services->alias('mautic.integration.bitrix24', MauticPlugin\HottourBitrix24Bundle\Integration\Bitrix24Integration::class);
    $services->alias('mautic.integration.samo', MauticPlugin\HottourBitrix24Bundle\Integration\SamoIntegration::class);
};
