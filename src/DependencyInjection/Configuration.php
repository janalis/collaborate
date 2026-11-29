<?php

declare(strict_types=1);

namespace Janalis\Collaborate\DependencyInjection;

use Janalis\Collaborate\Bridge\Bridge;
use Janalis\Collaborate\CollaborateBundle;
use Janalis\Collaborate\DependencyInjection\Section\CursorsSection;
use Janalis\Collaborate\DependencyInjection\Section\DraftsSection;
use Janalis\Collaborate\DependencyInjection\Section\HubSection;
use Janalis\Collaborate\DependencyInjection\Section\NotificationsSection;
use Janalis\Collaborate\DependencyInjection\Section\UpdatesSection;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;

/**
 * The `collaborate` configuration tree: each option with its default, its bounds and the checks its value
 * passes. {@see CollaborateBundle} describes its configuration with it and keeps the defaults its code
 * reads elsewhere, such as the colours a user's colour is picked from. Each branch has its builder in Section/.
 *
 * @internal
 */
final class Configuration
{
    public static function define(DefinitionConfigurator $definition): void
    {
        $definition
            ->rootNode()
            ->children()
            ->enumNode('bridge')
            ->info(
                'The admin the pages belong to: easyadmin, none (the host names its forms\' records), or auto for easyadmin when EasyAdminBundle is registered. Read when the container is compiled.',
            )
            ->values([Bridge::AUTO, Bridge::None->value, Bridge::EasyAdmin->value, Bridge::Drupal->value])
            ->defaultValue(Bridge::AUTO)
            ->validate()
            ->ifInArray([Bridge::Drupal->value])
            ->thenInvalid(
                'The drupal bridge is the janalis/collaborate_drupal module\'s: install it in Drupal, the bundle is not loaded there.',
            )
            ->end()
            ->end()
            ->scalarNode('identity')
            ->info('Service id of a Janalis\Collaborate\Identity\CollaboratorProviderInterface.')
            ->defaultValue('janalis_collaborate.identity.security')
            ->end()
            ->scalarNode('access')
            ->info('Service id of a Janalis\Collaborate\Access\DraftAccessCheckerInterface.')
            ->defaultValue('janalis_collaborate.access.role')
            ->end()
            ->scalarNode('role')
            ->info('Role every collaboration endpoint, grant and layer requires.')
            ->defaultValue('ROLE_ADMIN')
            ->end()
            ->scalarNode('system_label')
            ->info('Name shown for writes no editor made (a compaction, a reconciliation, the purge).')
            ->defaultValue('System')
            ->end()
            ->arrayNode('colors')
            ->info(
                'Colour names, matched by the stylesheet\'s colour map; a user\'s colour is its id modulo their count.',
            )
            ->scalarPrototype()
            ->end()
            ->defaultValue(CollaborateBundle::COLORS)
            ->requiresAtLeastOneElement()
            ->end()
            ->append(HubSection::node())
            ->append(CursorsSection::node())
            ->append(DraftsSection::node())
            ->append(NotificationsSection::node())
            ->append(UpdatesSection::node())
            ->end();
    }
}
