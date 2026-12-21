<?php
declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\GenericDataIndexBundle\DependencyInjection;

use Pimcore\Bundle\GenericDataIndexBundle\Enum\SearchIndex\ClientType;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Builder\VariableNodeDefinition;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * This is the class that validates and merges configuration from your app/config files.
 *
 * To learn more see {@link http://symfony.com/doc/current/cookbook/bundles/configuration.html}
 */

/**
 * @internal
 */
class Configuration implements ConfigurationInterface
{
    /**
     * {@inheritdoc}
     */
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('pimcore_generic_data_index');

        /** @var ArrayNodeDefinition $rootNode */
        $rootNode = $treeBuilder->getRootNode();

        // @phpstan-ignore-next-line
        $rootNode
            ->children()
                ->arrayNode('index_service')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('client_params')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('client_name')
                                    ->info('Name of search client from to be used.')
                                    ->defaultValue('default')
                                ->end()
                                ->scalarNode('client_type')
                                    ->info(sprintf(
                                        'Type of search client to be used. Allowed values: %s. Supports env vars.',
                                        implode(', ', array_column(ClientType::cases(), 'value'))
                                    ))
                                    ->defaultValue(ClientType::OPEN_SEARCH->value)
                                    ->validate()
                                        ->ifTrue(static function (mixed $value): bool {
                                            // Symfony's Config component already short-circuits env-var placeholders
                                            // before calling custom validators, so no explicit env-var guard is needed.
                                            // Non-strings (e.g. null) and empty strings are left to Symfony's own
                                            // type handling and to runtime validation in SearchClientFactory.
                                            if (!is_string($value) || $value === '') {
                                                return false;
                                            }

                                            return !in_array($value, array_column(ClientType::cases(), 'value'), true);
                                        })
                                        ->thenInvalid(sprintf(
                                            'Invalid client_type %%s. Allowed values: %s.',
                                            implode(', ', array_column(ClientType::cases(), 'value'))
                                        ))
                                    ->end()
                                ->end()
                                ->scalarNode('index_prefix')
                                    ->defaultValue('pimcore_')
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('search_settings')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('list_page_size')
                                    ->defaultValue(60)
                                ->end()
                                ->scalarNode('list_max_filter_options')
                                    ->defaultValue(500)
                                ->end()
                                ->integerNode('classification_store_max_filter_paths')
                                    ->info(
                                        'How many addresses one classification store key may occupy for a '
                                        . 'filter to span every group it is assigned to. One clause is spent '
                                        . 'per group, and the search engine caps a query at 1024 of them, so '
                                        . 'a key assigned across a very large store is rejected rather than '
                                        . 'silently failing.'
                                    )
                                    ->defaultValue(512)
                                ->end()
                                ->arrayNode('full_text_search_fields')
                                    ->info(
                                        'Fields a full-text search is run against when it does not name fields '
                                        . 'itself. Empty (default): the search engine expands it over all fields '
                                        . 'of the index. A short list keeps searches on large indices fast and '
                                        . 'below the field expansion limit.'
                                    )
                                    ->scalarPrototype()->end()
                                    ->defaultValue([])
                                ->end()
                                ->arrayNode('search_analyzer_attributes')
                                    ->useAttributeAsKey('type')
                                        ->prototype('scalar')
                                    ->end()
                                    ->arrayPrototype()
                                        ->children()
                                            ->append($this->buildVariableNode('fields'))
                                        ->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                        ->append($this->buildVariableNode('index_settings'))
                        ->arrayNode('reindex_settings')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('max_polls')
                                    ->min(1)
                                    ->defaultValue(720)
                                    ->info(
                                        'Maximum number of polling attempts when waiting for an async reindex '
                                        . 'task (default: 720 = 1 hour at 5-second intervals).',
                                    )
                                ->end()
                                ->integerNode('poll_interval')
                                    ->min(1)
                                    ->defaultValue(5)
                                    ->info('Seconds to wait between reindex task status polls.')
                                ->end()
                                ->enumNode('mapping_change_strategy')
                                    ->values(['recreate', 'copy'])
                                    ->defaultValue('recreate')
                                    ->info(
                                        'How a mapping change is applied to an index with documents written under '
                                        . 'the old mapping. "recreate" (default): the documents are copied as they '
                                        . 'are; if their old values do not fit the new mapping, the index is '
                                        . 'recreated empty and rebuilt from the database. "copy": fields whose old '
                                        . 'values do not fit are left out of the copy, so the documents stay '
                                        . 'searchable while the rebuild refills them; the index is recreated only as '
                                        . 'a last resort.'
                                    )
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('queue_settings')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('worker_count')
                                    ->defaultValue(1)
                                    ->validate()
                                        ->ifTrue(function ($value) {
                                            return $value < 1;
                                        })
                                        ->thenInvalid('Worker count must be at least 1.')
                                    ->end()
                                ->end()
                                ->scalarNode('min_batch_size')
                                    ->defaultValue(5)
                                ->end()
                                ->scalarNode('max_batch_size')
                                    ->defaultValue(400)
                                ->end()
                            ->end()
                        ->end()
                        ->enumNode('calculated_fields_index_mode')
                            ->values(['live', 'query_store'])
                            ->defaultValue('live')
                            ->info('Where index values of calculated fields come from: "live" executes the '
                                . 'calculator during indexing (default), "query_store" reads the save-time value '
                                . 'from the object query table and never executes the calculator while indexing.')
                        ->end()
                         ->arrayNode('system_fields_settings')
                            ->children()
                                ->append($this->buildSystemFieldsSettingsNode('general'))
                                ->append($this->buildSystemFieldsSettingsNode('document'))
                                ->append($this->buildSystemFieldsSettingsNode('data_object'))
                                ->append($this->buildSystemFieldsSettingsNode('asset'))
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('snapshot')
                    ->info(
                        'Export/import of the whole search index as a portable file bundle '
                        . '(generic-data-index:snapshot:*).',
                    )
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('storage')
                            ->info('Flysystem storage service id the snapshots are written to and read from.')
                            ->defaultValue('pimcore.generic_data_index_snapshot.storage')
                            ->cannotBeEmpty()
                        ->end()
                        ->integerNode('page_size')
                            ->info('Maximum documents fetched per search_after page during export.')
                            ->defaultValue(1000)
                            ->min(1)
                        ->end()
                        ->integerNode('page_bytes')
                            ->info(
                                'Adaptive raw JSON byte target per export page: pages shrink below page_size '
                                . 'as documents get larger. Not a hard ceiling, since document size is only '
                                . 'known after a page was fetched.',
                            )
                            ->defaultValue(16 * 1024 * 1024)
                            ->min(1)
                        ->end()
                        ->integerNode('bulk_size')
                            ->info('Maximum documents per bulk request during import.')
                            ->defaultValue(1000)
                            ->min(1)
                        ->end()
                        ->integerNode('import_workers')
                            ->info(
                                'Worker processes (bin/console subprocesses) that send bulk requests '
                                . 'concurrently during import; each keeps one request in flight. More '
                                . 'workers use the search engine\'s write threads in parallel (bounded by '
                                . 'its write queue).',
                            )
                            ->defaultValue(4)
                            ->min(1)
                        ->end()
                        ->integerNode('bulk_bytes')
                            ->info(
                                'Raw JSON byte budget per import bulk request. A request is sent as soon '
                                . 'as either bulk_size documents or this many bytes are pending.',
                            )
                            ->defaultValue(16 * 1024 * 1024)
                            ->min(1)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('index_versions')
                    ->info(
                        'Raise a number when code changes the indexed values without changing the mapping '
                        . '(calculators, UpdateIndexDataEvent subscribers, custom adapters). '
                        . 'generic-data-index:deployment:reindex with --all or the matching index option then '
                        . 'rebuilds that index from the database.',
                    )
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('assets')->defaultValue(0)->min(0)->end()
                        ->integerNode('documents')->defaultValue(0)->min(0)->end()
                        ->integerNode('folders')->defaultValue(0)->min(0)->end()
                        ->arrayNode('classes')
                            ->info('Class definition ID => version')
                            ->normalizeKeys(false)
                            ->useAttributeAsKey('id')
                            ->integerPrototype()->min(0)->end()
                        ->end()
                    ->end()
                ->end();

        // Here you should define the parameters that are allowed to
        // configure your bundle. See the documentation linked above for
        // more information on that topic.

        return $treeBuilder;
    }

    private function buildVariableNode(
        string $name,
        array $defaultValue = [],
        ?string $documentation = null
    ): NodeDefinition {
        $node = new VariableNodeDefinition($name);
        if ($documentation) {
            $node->info($documentation);
        }

        $node
            ->defaultValue($defaultValue)
            ->treatNullLike([])
            ->beforeNormalization()
            ->castToArray()
            ->end();

        return $node;
    }

    private function buildSystemFieldsSettingsNode(string $name): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition($name);
        // @phpstan-ignore-next-line
        $node
            ->useAttributeAsKey('field')
                ->prototype('scalar')
            ->end()
            ->arrayPrototype()
                ->children()
                    ->scalarNode('type')
                        ->isRequired()
                    ->end()
                    ->scalarNode('analyzer')
                    ->end()
                    ->scalarNode('ignore_above')
                    ->end()
                    ->append($this->buildVariableNode('properties'))
                    ->append($this->buildVariableNode('fields'))
                ->end()
            ->end();

        return $node;
    }
}
