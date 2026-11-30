<?php

declare(strict_types=1);

namespace Janalis\Collaborate\DependencyInjection\Section;

use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;

/**
 * A map whose keys are lowercase words joined by "-" or "_", kept as they are written. The topics and the types are such maps.
 *
 * @internal
 */
final class NamedMap
{
    /** A topic or notification type: what a database column of 64 characters holds. */
    private const string KEY = '/^[a-z][a-z0-9]*(?:[_-][a-z0-9]+)*$/D';

    public static function node(string $name, string $info): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition($name);
        $node
            ->info($info)
            ->useAttributeAsKey('name')
            ->normalizeKeys(false)
            ->performNoDeepMerging()
            ->validate()
            ->ifTrue(
                static fn(array $map): bool => (
                    [] !== array_filter(
                        array_keys($map),
                        static fn(int|string $key): bool => (
                            \strlen((string) $key) > 64
                            || !preg_match(self::KEY, (string) $key)
                        ),
                    )
                ),
            )
            ->thenInvalid(\ucfirst($name) . ' are lowercase words joined by "-" or "_", at most 64 characters: %s')
            ->end();

        return $node;
    }
}
