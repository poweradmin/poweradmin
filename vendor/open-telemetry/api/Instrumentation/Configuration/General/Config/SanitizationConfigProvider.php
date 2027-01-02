<?php

declare(strict_types=1);

namespace OpenTelemetry\API\Instrumentation\Configuration\General\Config;

use Closure;
use InvalidArgumentException;
use function is_string;
use OpenTelemetry\API\Configuration\Config\ComponentProvider;
use OpenTelemetry\API\Configuration\Config\ComponentProviderRegistry;
use OpenTelemetry\API\Configuration\Context;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\GeneralInstrumentationConfiguration;
use OpenTelemetry\API\Instrumentation\Configuration\General\SanitizationConfig;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;

/**
 * Provides `instrumentation/development.general.sanitization`. The node is declared next to
 * {@see SanitizationConfig}, so that it and the array shape the class documents change together.
 *
 * @internal
 * @implements ComponentProvider<GeneralInstrumentationConfiguration>
 */
class SanitizationConfigProvider implements ComponentProvider
{
    /**
     * @param array{url?: array{sensitive_query_parameters?: list<string>|null}} $properties
     */
    #[\Override]
    public function createPlugin(array $properties, Context $context): GeneralInstrumentationConfiguration
    {
        return new SanitizationConfig($properties);
    }

    #[\Override]
    public function getConfig(ComponentProviderRegistry $registry, NodeBuilder $builder): ArrayNodeDefinition
    {
        $node = $builder->arrayNode('sanitization');
        $node
            ->ignoreExtraKeys()
            ->children()
                ->arrayNode('url')
                    ->ignoreExtraKeys()
                    ->children()
                        // Null, and not an empty list, when the key is absent: an empty list
                        // disables the redaction, and an absent key leaves the defaults in place.
                        ->arrayNode('sensitive_query_parameters')
                            ->defaultNull()
                            ->scalarPrototype()->validate()->always(self::ensureString())->end()->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $node;
    }

    /**
     * A copy of `OpenTelemetry\Config\SDK\Configuration\Validation::ensureString()`, which this
     * package cannot depend on.
     */
    private static function ensureString(): Closure
    {
        return static function (mixed $value): ?string {
            if ($value === null) {
                return null;
            }
            if (!is_string($value)) {
                throw new InvalidArgumentException('must be of type string');
            }

            return $value;
        };
    }
}
