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

namespace Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore;

use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\SearchIndexConfigService;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig\Listing as KeyConfigListing;

/**
 * @internal
 */
final readonly class KeyLookupListingFactory implements KeyLookupListingFactoryInterface
{
    public function __construct(
        private ClassDefinitionResolverInterface $classDefinitionResolver,
    ) {
    }

    public function findClassDefinitionByName(string $name): ?ClassDefinition
    {
        $classDefinition = $this->classDefinitionResolver->getByName($name);
        if ($classDefinition !== null) {
            return $classDefinition;
        }

        // the entity name of a class index, which carries the class name lowercased
        if (str_starts_with($name, SearchIndexConfigService::CLASS_INDEX_PREFIX)) {
            $name = substr($name, strlen(SearchIndexConfigService::CLASS_INDEX_PREFIX));
        }

        $listing = new ClassDefinition\Listing();
        $listing->setCondition('LOWER(name) = ?', [strtolower($name)]);

        return $listing->getClasses()[0] ?? null;
    }

    public function findKeyConfigs(string $keyName, int $storeId): array
    {
        $listing = new KeyConfigListing();
        $listing->setCondition('name = ? AND storeId = ?', [$keyName, $storeId]);

        /** @var KeyConfig[] $keys */
        $keys = $listing->getList();

        return $keys;
    }
}
