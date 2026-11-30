<?php

declare(strict_types=1);

namespace Janalis\Collaborate\DependencyInjection\Section;

use Janalis\Collaborate\CollaborateBundle;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;

/**
 * The `cursors` branch: pointers, carets, presence and the markup they find records in.
 *
 * @internal
 */
final class CursorsSection
{
    /** A region or popup kind, or an attribute name. */
    private const string NAME = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D';

    public static function node(): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition('cursors');
        $node
            ->canBeDisabled()
            ->children()
            ->scalarNode('rate_limiter')
            ->info('Rate limiter factory service id for cursor events, or null.')
            ->defaultNull()
            ->end()
            ->integerNode('grant_ttl')
            ->info('Page grant lifetime, seconds.')
            ->defaultValue(36_000)
            ->min(60)
            ->end()
            ->integerNode('throttle')
            ->info('Minimum interval between two cursor events of a tab, milliseconds.')
            ->defaultValue(100)
            ->min(16)
            ->end()
            ->integerNode('heartbeat')
            ->info('Heartbeat interval, seconds.')
            ->defaultValue(5)
            ->min(1)
            ->end()
            ->integerNode('expiry')
            ->info('Seconds of silence after which a peer and its presence leave.')
            ->defaultValue(15)
            ->min(2)
            ->end()
            ->integerNode('max_avatars')
            ->info('Peers shown in the header before a +N counter.')
            ->defaultValue(5)
            ->min(1)
            ->end()
            ->integerNode('max_event_bytes')
            ->info('Largest cursor event body, bytes.')
            ->defaultValue(4096)
            ->min(512)
            ->end()
            ->scalarNode('places')
            ->info(
                'Service id of a Janalis\Collaborate\Cursor\PlaceProviderInterface naming the room of a page, or null for its route, parameters and query.',
            )
            ->defaultNull()
            ->end()
            ->arrayNode('ignored_parameters')
            ->info('Route and query parameters that do not separate rooms (without a place provider).')
            ->scalarPrototype()
            ->end()
            ->defaultValue(CollaborateBundle::IGNORED_PARAMETERS)
            ->end()
            ->arrayNode('regions')
            ->info(
                'The regions of a page, name => selector, the first one an element is in naming it: a pointer is placed from the root of its region on the peers\' pages. Empty for the bridge\'s.',
            )
            ->useAttributeAsKey('name')
            // `mobile-header` stays one: keys are not `-` to `_` normalized.
            ->normalizeKeys(false)
            ->performNoDeepMerging()
            ->validate()
            ->ifTrue(
                static fn(array $regions): bool => (
                    [] !== array_filter(
                        array_keys($regions),
                        static fn(int|string $name): bool => !preg_match(self::NAME, (string) $name),
                    )
                ),
            )
            ->thenInvalid('Region names are lowercase words joined by "-": %s')
            ->end()
            ->scalarPrototype()
            ->cannotBeEmpty()
            ->end()
            ->defaultValue([])
            ->end()
            ->scalarNode('key_attribute')
            ->info(
                'Attribute naming a record wherever a page shows it (e.g. data-key): a pointer on it is placed from the record, whatever element shows it; null for none.',
            )
            ->defaultNull()
            ->validate()
            ->ifTrue(
                static fn(mixed $name): bool => (
                    null !== $name
                    && (!\is_string($name) || !preg_match(self::NAME, $name))
                ),
            )
            ->thenInvalid('The key attribute is a lowercase attribute name: %s')
            ->end()
            ->end()
            ->scalarNode('key_scope')
            ->info('Where the records a page shows are found, for markers, popups and finding a peer.')
            ->defaultValue('body')
            ->cannotBeEmpty()
            ->end()
            ->arrayNode('anchor_attributes')
            ->info('Attributes that name an element on the way from its region to a pointer, in order of preference.')
            ->scalarPrototype()
            ->validate()
            ->ifTrue(static fn(mixed $name): bool => !\is_string($name) || !preg_match(self::NAME, $name))
            ->thenInvalid('Anchor attributes are lowercase attribute names: %s')
            ->end()
            ->end()
            ->defaultValue(CollaborateBundle::ANCHOR_ATTRIBUTES)
            ->end()
            ->booleanNode('anchor_classes')
            ->info('Name an element by a class no sibling shares before its rank among its siblings.')
            ->defaultFalse()
            ->end()
            ->arrayNode('caret_regions')
            ->info('Regions whose text fields share their caret; empty for every region.')
            ->scalarPrototype()
            ->end()
            ->defaultValue([])
            ->end()
            ->arrayNode('popups')
            ->info(
                'Kinds of popup a peer may have open on a record (data-collaborate-popup="<kind>" beside the key attribute), each with what the presence menu says of a peer in it and the line under its title, both translated in the collaborate domain.',
            )
            ->useAttributeAsKey('kind')
            ->normalizeKeys(false)
            ->performNoDeepMerging()
            ->validate()
            ->ifTrue(
                static fn(array $popups): bool => (
                    [] !== array_filter(
                        array_keys($popups),
                        static fn(int|string $kind): bool => !preg_match(self::NAME, (string) $kind),
                    )
                ),
            )
            ->thenInvalid('Popup kinds are lowercase words joined by "-": %s')
            ->end()
            ->arrayPrototype()
            ->children()
            ->scalarNode('where')
            ->info('Where a peer is, %name% naming the record.')
            ->defaultValue('in %%name%%')
            ->end()
            ->scalarNode('line')
            ->info('The line under the popup\'s title, %names% naming the peers.')
            ->defaultValue('Also open by %%names%%.')
            ->end()
            ->end()
            ->end()
            ->defaultValue([])
            ->end()
            ->integerNode('idle')
            ->info('Seconds after which a pointer that did not move is dimmed and its peer said idle; 0 never.')
            ->defaultValue(0)
            ->min(0)
            ->end()
            ->booleanNode('markers')
            ->info('Mark the records peers point at or have a popup of (requires key_attribute).')
            ->defaultFalse()
            ->end()
            ->scalarNode('edges')
            ->info('Selector of the panes whose edge shows an arrow for a pointer scrolled out of them, or null.')
            ->defaultNull()
            ->end()
            ->booleanNode('top_layer')
            ->info('Draw pointers in the top layer (a popover), above an open modal dialog.')
            ->defaultFalse()
            ->end()
            ->enumNode('presence')
            ->info('Peers in the header as avatars, or as the button of a menu that finds them.')
            ->values(['avatars', 'menu'])
            ->defaultValue('avatars')
            ->end()
            ->booleanNode('distinct_colors')
            ->info(
                'Draw a peer in the colour farthest from the others when an earlier one has theirs or one beside it in the colours list; otherwise in the colour the server picks.',
            )
            ->defaultFalse()
            ->end()
            ->booleanNode('silent_alone')
            ->info('Send no pointer while nobody else is on the page: a peer who comes says hello and is answered.')
            ->defaultFalse()
            ->end()
            ->booleanNode('share_stream')
            ->info(
                'Over HTTP/1.1, let one tab of a browser share its cursor at a time (Web Locks): each stream holds one of the six connections a browser opens to a site.',
            )
            ->defaultFalse()
            ->end()
            ->end();

        return $node;
    }
}
