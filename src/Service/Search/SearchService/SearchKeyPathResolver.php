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

namespace Pimcore\Bundle\GenericDataIndexBundle\Service\Search\SearchService;

use Pimcore\Bundle\GenericDataIndexBundle\Exception\InvalidArgumentException;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\DataObject\DataObjectSearch;
use Pimcore\Bundle\GenericDataIndexBundle\Model\Search\Interfaces\SearchInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\CachedSearchIndexMappingServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyPathResolverInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\ClassificationStore\KeyPathSet;

/**
 * Answers {@see KeyPathResolverInterface} for the indices one search actually reads, which is
 * what a search modifier has in hand instead of a class name and a mapping.
 *
 * @internal
 */
final readonly class SearchKeyPathResolver implements SearchKeyPathResolverInterface
{
    public function __construct(
        private IndexNameResolverInterface $indexNameResolver,
        private CachedSearchIndexMappingServiceInterface $searchIndexMappingService,
        private KeyPathResolverInterface $keyPathResolver,
    ) {
    }

    public function resolveForSearch(
        SearchInterface $search,
        string $storeField,
        ?string $keyName,
        ?string $keySegment,
        ?string $locale
    ): ?KeyPathSet {
        $indexMappings = $this->searchIndexMappingService->getMapping(
            $this->indexNameResolver->resolveIndexName($search)
        );

        if ($keySegment !== null) {
            return $this->keyPathResolver->resolveBySegment($storeField, $keySegment, $locale, $indexMappings);
        }

        if ($keyName === null) {
            return null;
        }

        return $this->keyPathResolver->resolve(
            $this->className($search, $storeField, $keyName),
            $storeField,
            $keyName,
            $locale,
            $indexMappings
        );
    }

    /**
     * The class whose store the name is looked up in, which the search has to name.
     *
     * A name is unique within a store, and which store a field belongs to is a property of the
     * class that declares the field - so a name is only an address once a class is named. An
     * unscoped data object search reads the global alias, which stands for every class index at
     * once and is not a class: no key configuration is found under it, and the filter would
     * answer the empty result as if the key were simply not indexed. That answer cannot be told
     * apart from a real miss, so the caller is told what is missing instead. A search of another
     * element type carries no class at all, and classification stores are a data object field.
     *
     * Addressing the key by its index segment reads no configuration and needs no class.
     */
    private function className(SearchInterface $search, string $storeField, string $keyName): string
    {
        $className = $search instanceof DataObjectSearch
            ? $search->getClassDefinition()?->getName()
            : null;

        if ($className === null || $className === '') {
            throw new InvalidArgumentException(sprintf(
                'Classification store key `%s` of field `%s` is addressed by name, which is looked '
                . 'up in the store of one class, and the search names none. Restrict the search to '
                . 'a class, or address the key by its index segment.',
                $keyName,
                $storeField
            ));
        }

        return $className;
    }
}
