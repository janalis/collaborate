<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Tests\Application\Host;

use Janalis\Collaborate\Notification\Messenger\SendNotification;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;

/** The library on a bus that routes its notifications alone: a push is handled where it is dispatched. */
final class HostInlinePushKernel extends HostKernel
{
    public const string TRANSPORT = 'notifications';

    #[\Override]
    public static function app(): string
    {
        return 'hostinline';
    }

    #[\Override]
    protected function configureApp(ContainerConfigurator $container, ServicesConfigurator $services): void
    {
        parent::configureApp($container, $services);
        $container->extension('framework', [
            'messenger' => [
                'transports' => [self::TRANSPORT => 'in-memory://?serialize=true'],
                'routing' => [SendNotification::class => self::TRANSPORT],
            ],
        ]);
        $container->extension('collaborate', ['notifications' => ['bus' => 'messenger.default_bus']]);
    }
}
