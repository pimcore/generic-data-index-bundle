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

use Pimcore\Bundle\GenericDataIndexBundle\Model\SearchIndexAdapter\MappingProperty;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\LanguageServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition\Data\Classificationstore;

/**
 * Resolves a classification store key by the name a person knows it under.
 *
 * The name is not an address: it is unique only within its store, the index addresses a key by
 * its identifier, and the language node a key sits under is a property of the key rather than of
 * the store. All three are configuration, which is why this is the only part of resolving a key
 * across its groups that reads any.
 *
 * @internal
 */
final readonly class KeyLookup implements KeyLookupInterface
{
    public function __construct(
        private KeyLookupListingFactoryInterface $listingFactory,
        private IndexSegmentServiceInterface $indexSegmentService,
        private KeyLocaleServiceInterface $keyLocaleService,
        private LanguageServiceInterface $languageService,
    ) {
    }

    public function findSegmentsWithLocales(string $className, string $storeField, string $keyName): array
    {
        $fieldDefinition = $this->getFieldDefinition($className, $storeField);
        if ($fieldDefinition === null) {
            return [];
        }

        $segments = [];
        foreach ($this->listingFactory->findKeyConfigs($keyName, $fieldDefinition->getStoreId()) as $keyConfig) {
            $keyId = (int) $keyConfig->getId();
            $segment = $this->indexSegmentService->getKeySegment($keyId);
            if ($segment === null) {
                continue;
            }

            $segments[$segment] = $this->keyLocaleService->getLocalesForKey(
                $keyId,
                $fieldDefinition,
                $this->candidateLanguages()
            );
        }

        return $segments;
    }

    private function getFieldDefinition(string $className, string $storeField): ?Classificationstore
    {
        $classDefinition = $this->listingFactory->findClassDefinitionByName($className);
        $definition = $classDefinition?->getFieldDefinition($storeField);

        return $definition instanceof Classificationstore ? $definition : null;
    }

    /**
     * @return string[]
     */
    private function candidateLanguages(): array
    {
        return array_merge([MappingProperty::NOT_LOCALIZED_KEY], $this->languageService->getValidLanguages());
    }
}
