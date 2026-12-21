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

use Exception;
use InvalidArgumentException;
use Pimcore\Bundle\GenericDataIndexBundle\MessageHandler\DispatchQueueMessagesHandler;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\DefaultSearch\DefaultSearchService;
use Pimcore\Bundle\GenericDataIndexBundle\SearchIndexAdapter\SearchIndexServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyPathResolverInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\Deployment\DeploymentReindexServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\Deployment\IndexStateServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexService\IndexLockInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\Mapping\IndexCopyServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\SearchIndexConfigServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\Snapshot\BulkChunkWriter;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\Snapshot\BulkDispatcherFactory;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\Snapshot\SnapshotExporterInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\Snapshot\SnapshotStorageInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Status\IndexQueueStatusService;
use Pimcore\SearchClient\SearchClientInterface;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface as DIContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * This is the class that loads and manages your bundle configuration.
 *
 * @link http://symfony.com/doc/current/cookbook/bundles/extension.html
 */

/**
 * @internal
 */
class PimcoreGenericDataIndexExtension extends Extension implements PrependExtensionInterface
{
    /**
     * {@inheritdoc}
     *
     * @throws Exception
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $config = $this->processConfiguration($configuration, $configs);

        $loader = new Loader\YamlFileLoader($container, new FileLocator(__DIR__.'/../../config'));
        $loader->load('services.yaml');

        $this->registerIndexServiceParams($container, $config['index_service']);
        $this->registerSnapshotParams($container, $config['snapshot']);

        $container->getDefinition(IndexStateServiceInterface::class)
            ->setArgument('$indexVersions', $config['index_versions']);
    }

    /**
     * @throws Exception
     */
    public function prepend(ContainerBuilder $container): void
    {
        if ($container->hasExtension('doctrine_migrations')) {
            $loader = new YamlFileLoader(
                $container,
                new FileLocator(__DIR__ . '/../../config')
            );

            $loader->load('doctrine_migrations.yaml');
        }

        $config = $this->getParsedConfig(__DIR__ . '/../../config/doctrine.yaml');

        $container->prependExtensionConfig('doctrine', $config['doctrine']);

        // Dedicated log channel so Generic Data Index logs can be filtered, raised to debug, or
        // routed separately from the rest of the application. Additive: the channel is still
        // handled by the application's existing handlers, it is only tagged distinctly.
        if ($container->hasExtension('monolog')) {
            $container->prependExtensionConfig('monolog', [
                'channels' => ['pimcore_generic_data_index'],
            ]);
        }

        if ($container->hasExtension('flysystem')) {
            $container->prependExtensionConfig('flysystem', [
                'storages' => [
                    'pimcore.generic_data_index_snapshot.storage' => [
                        'adapter' => 'local',
                        'visibility' => 'private',
                        'options' => [
                            'directory' => '%kernel.project_dir%/var/generic-data-index/snapshots',
                        ],
                    ],
                ],
            ]);
        }
    }

    private function registerIndexServiceParams(ContainerBuilder $container, array $indexSettings): void
    {
        $indexSettings['index_settings'] = $this->getIndexSettings($indexSettings['index_settings']);
        $definition = $container->getDefinition(SearchIndexConfigServiceInterface::class);
        $definition->setArgument('$clientType', $indexSettings['client_params']['client_type']);
        $definition->setArgument('$indexPrefix', $indexSettings['client_params']['index_prefix']);
        $definition->setArgument('$indexSettings', $indexSettings['index_settings']);
        $definition->setArgument('$searchSettings', $indexSettings['search_settings']);
        $definition->setArgument('$systemFieldsSettings', $indexSettings['system_fields_settings']);

        $resolverDefinition = $container->getDefinition(
            \Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\CalculatedFieldsIndexModeResolverInterface::class
        );
        $resolverDefinition->setArgument('$configuredMode', $indexSettings['calculated_fields_index_mode']);

        $container
            ->getDefinition(KeyPathResolverInterface::class)
            ->setArgument(
                '$maxPaths',
                $indexSettings['search_settings']['classification_store_max_filter_paths']
            );

        $this->registerSearchClient($container, $indexSettings['client_params']);

        $container->getDefinition(IndexQueueStatusService::class)
            ->setArgument('$clientName', $indexSettings['client_params']['client_name']);

        $container->setParameter(
            'generic-data-index.index-prefix',
            $indexSettings['client_params']['index_prefix']
        );

        $definition = $container->getDefinition(DispatchQueueMessagesHandler::class);
        $definition->setArgument('$queueSettings', $indexSettings['queue_settings']);

        $definition = $container->getDefinition(SearchIndexServiceInterface::class);
        if ($definition->getClass() === DefaultSearchService::class) {
            $definition->setArgument('$reindexMaxPolls', $indexSettings['reindex_settings']['max_polls']);
            $definition->setArgument(
                '$reindexPollIntervalSeconds',
                $indexSettings['reindex_settings']['poll_interval'],
            );
        }

        $definition = $container->getDefinition(IndexLockInterface::class);
        $definition->setArgument('$reindexMaxPolls', $indexSettings['reindex_settings']['max_polls']);
        $definition->setArgument('$reindexPollIntervalSeconds', $indexSettings['reindex_settings']['poll_interval']);

        $mappingChangeStrategy = $indexSettings['reindex_settings']['mapping_change_strategy'];
        $container->getDefinition(IndexCopyServiceInterface::class)
            ->setArgument('$mappingChangeStrategy', $mappingChangeStrategy);
        $container->getDefinition(DeploymentReindexServiceInterface::class)
            ->setArgument('$mappingChangeStrategy', $mappingChangeStrategy);
    }

    private function registerSnapshotParams(ContainerBuilder $container, array $snapshotSettings): void
    {
        $storage = $container->getDefinition(SnapshotStorageInterface::class);
        $storage->setArgument('$filesystem', new Reference($snapshotSettings['storage']));

        $container->getDefinition(SnapshotExporterInterface::class)
            ->setArgument('$pageSize', $snapshotSettings['page_size'])
            ->setArgument('$pageBytes', $snapshotSettings['page_bytes']);
        $container->getDefinition(BulkChunkWriter::class)
            ->setArgument('$bulkSize', $snapshotSettings['bulk_size'])
            ->setArgument('$bulkBytes', $snapshotSettings['bulk_bytes']);
        $container->getDefinition(BulkDispatcherFactory::class)
            ->setArgument('$workers', $snapshotSettings['import_workers']);
    }

    private function getIndexSettings(array $indexSettings): array
    {
        $defaultIndexSettings = $this->getParsedConfig(
            __DIR__ . '/../../config/pimcore/default_index_settings.yaml'
        );

        return $this->mergeConfig($defaultIndexSettings, $indexSettings);
    }

    private function mergeConfig(array $default, array $custom): array
    {
        foreach ($custom as $key => $value) {
            $default[$key] = is_array($value) && isset($default[$key]) && is_array($default[$key])
                ? $this->mergeConfig($default[$key], $value)
                : $value;
        }

        return $default;
    }

    /**
     * @throws InvalidArgumentException
     */
    private function getParsedConfig(string $fileLocation): array
    {
        try {
            return Yaml::parseFile($fileLocation);
        } catch (ParseException $e) {
            throw new InvalidArgumentException(
                sprintf('The file "%s" does not contain valid YAML.', $fileLocation),
                0,
                $e
            );
        }
    }

    private function registerSearchClient(ContainerBuilder $container, array $clientParams): void
    {
        $clientType = $clientParams['client_type'];
        $clientName = $clientParams['client_name'];

        // Build the factory with NULL_ON_INVALID_REFERENCE so an uninstalled client bundle
        // only triggers an error when that client type is actually requested at runtime.
        $factoryDef = (new Definition(SearchClientFactory::class))
            ->setArguments([
                '$clientType' => $clientType,
                '$openSearchClient' => new Reference(
                    'pimcore.openSearch.custom_client.' . $clientName,
                    DIContainerInterface::NULL_ON_INVALID_REFERENCE
                ),
                '$elasticsearchClient' => new Reference(
                    'pimcore.elasticsearch.custom_client.' . $clientName,
                    DIContainerInterface::NULL_ON_INVALID_REFERENCE
                ),
            ])
            ->setPublic(false);
        $container->setDefinition('generic-data-index.search-client-factory', $factoryDef);

        $clientDef = (new Definition(SearchClientInterface::class))
            ->setFactory([new Reference('generic-data-index.search-client-factory'), 'resolve'])
            ->setPublic(false);
        $container->setDefinition('generic-data-index.search-client', $clientDef);
    }
}
